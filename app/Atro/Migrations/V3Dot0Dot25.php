<?php
/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

declare(strict_types=1);

namespace Atro\Migrations;

use Atro\Core\Migration\Base;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type;

class V3Dot0Dot25 extends Base
{
    private const MULTI_PARENTS_BY_DEFAULT = ['Attribute'];

    private const HIERARCHY_COLUMNS = [
        'id',
        'deleted',
        'created_at',
        'modified_at',
        'created_by_id',
        'modified_by_id',
        'entity_id',
        'parent_id',
        'hierarchy_sort_order'
    ];

    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-18 18:00:00');
    }

    public function up(): void
    {
        $schemaManager = $this->getDbal()->createSchemaManager();
        $scopes = $this->getCustomScopes();
        $multiParents = $this->getMultiParentsMap($scopes);

        $items = [];
        foreach ($schemaManager->listTableNames() as $hierarchyTableName) {
            if (!str_ends_with($hierarchyTableName, '_hierarchy')) {
                continue;
            }

            $tableName = substr($hierarchyTableName, 0, -strlen('_hierarchy'));
            if (!$schemaManager->tablesExist([$tableName])) {
                continue;
            }

            $hierarchyColumns = $schemaManager->listTableColumns($hierarchyTableName);
            $columns = $schemaManager->listTableColumns($tableName);
            if (!isset($hierarchyColumns['entity_id'], $hierarchyColumns['parent_id'], $columns['routes'])) {
                continue;
            }

            $entityName = str_replace(' ', '', ucwords(str_replace('_', ' ', $tableName)));
            if (!empty($multiParents[$entityName])) {
                continue;
            }

            $items[$entityName] = [
                'tableName'          => $tableName,
                'hierarchyTableName' => $hierarchyTableName,
                'columns'            => array_diff_key($hierarchyColumns, array_flip(self::HIERARCHY_COLUMNS))
            ];
        }

        foreach ($items as $entityName => $item) {
            $primaryEntity = $scopes[$entityName]['primaryEntityId'] ?? null;
            $columns = $item['columns'] + (!empty($primaryEntity) ? ($items[$primaryEntity]['columns'] ?? []) : []);

            $this->addColumns($item['tableName'], $columns);
            $this->copyData($item['tableName'], $item['hierarchyTableName'], array_keys($item['columns']));
            $this->updateLayouts($entityName);
        }

        foreach ($items as $item) {
            $this->getDbal()->executeStatement('DROP TABLE ' . $this->getDbal()->quoteIdentifier($item['hierarchyTableName']));
        }
    }

    private function getCustomScopes(): array
    {
        $scopes = [];
        foreach (glob('data/metadata/scopes/*.json') ?: [] as $file) {
            $data = json_decode((string)file_get_contents($file), true);
            if (is_array($data)) {
                $scopes[basename($file, '.json')] = $data;
            }
        }

        return $scopes;
    }

    private function getMultiParentsMap(array $scopes): array
    {
        $result = array_fill_keys(self::MULTI_PARENTS_BY_DEFAULT, true);
        foreach ($scopes as $scope => $scopeDefs) {
            if (array_key_exists('multiParents', $scopeDefs)) {
                $result[$scope] = !empty($scopeDefs['multiParents']);
            }
        }

        foreach ($scopes as $scope => $scopeDefs) {
            if (!empty($scopeDefs['primaryEntityId'])) {
                $result[$scope] = !empty($result[$scopeDefs['primaryEntityId']]);
            }
        }

        $result['Folder'] = false;

        return $result;
    }

    private function addColumns(string $tableName, array $columns): void
    {
        $fromSchema = $this->getCurrentSchema();
        $toSchema = clone $fromSchema;

        $table = $toSchema->getTable($tableName);

        if (!$table->hasColumn('parent_id')) {
            $table->addColumn('parent_id', 'string', ['length' => 36, 'notnull' => false]);
        }

        $indexName = $this->generateIndexName($tableName, 'parent_id');
        if (!$table->hasIndex($indexName)) {
            $table->addIndex(['parent_id', 'deleted'], $indexName);
        }

        foreach ($columns as $columnName => $column) {
            if ($table->hasColumn($columnName)) {
                continue;
            }

            $options = $column->toArray();
            unset($options['name'], $options['type']);

            $table->addColumn($columnName, Type::getTypeRegistry()->lookupName($column->getType()), $options);
        }

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }
    }

    private function generateIndexName(string $tableName, string $column): string
    {
        $name = $tableName . '_' . $column;
        if (strlen($name) > 55) {
            $name = md5($name);
        }

        return 'IDX_' . strtoupper($name);
    }

    private function copyData(string $tableName, string $hierarchyTableName, array $additionalColumns): void
    {
        $conn = $this->getDbal();
        $table = $conn->quoteIdentifier($tableName);
        $hierarchyTable = $conn->quoteIdentifier($hierarchyTableName);

        $conn->executeStatement(
            "UPDATE $table SET parent_id = (SELECT MIN(h.parent_id) FROM $hierarchyTable h WHERE h.entity_id = $table.id AND h.deleted = :false) WHERE parent_id IS NULL",
            ['false' => false],
            ['false' => ParameterType::BOOLEAN]
        );

        foreach ($additionalColumns as $columnName) {
            $column = $conn->quoteIdentifier($columnName);
            $conn->executeStatement(
                "UPDATE $table SET $column = (SELECT h.$column FROM $hierarchyTable h WHERE h.entity_id = $table.id AND h.parent_id = $table.parent_id AND h.deleted = :false LIMIT 1) WHERE parent_id IS NOT NULL",
                ['false' => false],
                ['false' => ParameterType::BOOLEAN]
            );
        }
    }

    private function updateLayouts(string $entityName): void
    {
        $conn = $this->getDbal();

        $layoutsIds = $conn->createQueryBuilder()
            ->select('id')
            ->from('layout')
            ->where('entity = :entity')
            ->setParameter('entity', $entityName)
            ->fetchFirstColumn();

        if (empty($layoutsIds)) {
            return;
        }

        $conn->createQueryBuilder()
            ->update('layout_list_item')
            ->set('name', ':parent')
            ->where('name = :parents')
            ->andWhere('layout_id IN (:layoutsIds)')
            ->setParameter('parent', 'parent')
            ->setParameter('parents', 'parents')
            ->setParameter('layoutsIds', $layoutsIds, $conn::PARAM_STR_ARRAY)
            ->executeStatement();

        $sectionsIds = $conn->createQueryBuilder()
            ->select('id')
            ->from('layout_section')
            ->where('layout_id IN (:layoutsIds)')
            ->setParameter('layoutsIds', $layoutsIds, $conn::PARAM_STR_ARRAY)
            ->fetchFirstColumn();

        if (!empty($sectionsIds)) {
            $conn->createQueryBuilder()
                ->update('layout_row_item')
                ->set('name', ':parent')
                ->where('name = :parents')
                ->andWhere('section_id IN (:sectionsIds)')
                ->setParameter('parent', 'parent')
                ->setParameter('parents', 'parents')
                ->setParameter('sectionsIds', $sectionsIds, $conn::PARAM_STR_ARRAY)
                ->executeStatement();
        }

        $conn->createQueryBuilder()
            ->delete('layout_relationship_item')
            ->where('name = :parents')
            ->andWhere('layout_id IN (:layoutsIds)')
            ->setParameter('parents', 'parents')
            ->setParameter('layoutsIds', $layoutsIds, $conn::PARAM_STR_ARRAY)
            ->executeStatement();
    }
}
