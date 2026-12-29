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

    private const METADATA_PATH = 'data/metadata';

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

    private const HIERARCHY_FIELDS = [
        'id',
        'deleted',
        'createdAt',
        'modifiedAt',
        'createdBy',
        'modifiedBy',
        'entity',
        'parent',
        'hierarchySortOrder'
    ];

    private const COLUMN_OPTIONS = ['default', 'notnull', 'length', 'precision', 'scale', 'fixed', 'unsigned', 'comment'];

    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-18 18:00:00');
    }

    public function up(): void
    {
        $schemaManager = $this->getDbal()->createSchemaManager();
        $scopes = $this->getCustomMetadata('scopes');
        $entityDefs = $this->getCustomMetadata('entityDefs');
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
                'tableName'             => $tableName,
                'hierarchyTableName'    => $hierarchyTableName,
                'columns'               => array_diff_key($hierarchyColumns, array_flip(self::HIERARCHY_COLUMNS)),
                'existingColumns'       => array_keys($columns),
                'hasHierarchySortOrder' => isset($hierarchyColumns['hierarchy_sort_order'])
            ];
        }

        $this->validate($items, $entityDefs);

        foreach ($items as $entityName => $item) {
            $primaryEntity = $scopes[$entityName]['primaryEntityId'] ?? null;
            $columns = $item['columns'] + (!empty($primaryEntity) ? ($items[$primaryEntity]['columns'] ?? []) : []);

            $this->addColumns($item['tableName'], $columns);
            $this->copyData($item['tableName'], $item['hierarchyTableName'], array_keys($item['columns']));
            if (in_array('sort_order', $item['existingColumns'], true) && $item['hasHierarchySortOrder']) {
                $this->copySortOrder($item['tableName'], $item['hierarchyTableName']);
            }
            $this->updateForeignKeys($entityName, $item['hierarchyTableName'], $entityDefs);
            $this->moveMetadata($entityName);
            $this->moveTranslations($entityName);
            $this->updateLayouts($entityName);
        }

        foreach ($items as $item) {
            $this->getDbal()->executeStatement('DROP TABLE ' . $this->getDbal()->quoteIdentifier($item['hierarchyTableName']));
        }
    }

    private function getCustomMetadata(string $type): array
    {
        $result = [];
        foreach (glob(self::METADATA_PATH . "/$type/*.json") ?: [] as $file) {
            $data = json_decode((string)file_get_contents($file), true);
            if (is_array($data)) {
                $result[basename($file, '.json')] = $data;
            }
        }

        return $result;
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

    private function validate(array $items, array $entityDefs): void
    {
        $errors = [];
        foreach ($items as $entityName => $item) {
            $relationEntityName = "{$entityName}Hierarchy";

            foreach (array_keys($item['columns']) as $columnName) {
                if (in_array($columnName, $item['existingColumns'], true)) {
                    $errors[] = "$relationEntityName.$columnName conflicts with the column of $entityName";
                }
            }

            $defs = $entityDefs[$relationEntityName] ?? [];
            foreach (['fields', 'links'] as $type) {
                foreach (array_keys($defs[$type] ?? []) as $name) {
                    if (!in_array($name, self::HIERARCHY_FIELDS, true) && isset($entityDefs[$entityName][$type][$name])) {
                        $errors[] = "$relationEntityName.$name conflicts with the field of $entityName";
                    }
                }
            }

            foreach ($defs['links'] ?? [] as $link => $linkDefs) {
                if (!empty($linkDefs['relationName'])) {
                    $errors[] = "$relationEntityName.$link is a many-to-many relation";
                }
            }

            foreach ($entityDefs as $scope => $scopeDefs) {
                foreach ($scopeDefs['links'] ?? [] as $link => $linkDefs) {
                    if (($linkDefs['entity'] ?? null) === $relationEntityName && !empty($linkDefs['relationName'])) {
                        $errors[] = "$scope.$link is a many-to-many relation with $relationEntityName";
                    }
                }
            }
        }

        if (!empty($errors)) {
            throw new \Exception('Fields of the hierarchy links cannot be moved to the entities, rename or delete them before the update: ' . implode('; ', array_unique($errors)));
        }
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

            $options = array_intersect_key($column->toArray(), array_flip(self::COLUMN_OPTIONS));
            $options['platformOptions'] = $column->getPlatformOptions();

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
            "DELETE FROM $hierarchyTable WHERE NOT EXISTS (SELECT p.id FROM $table p WHERE p.id = $hierarchyTable.parent_id AND p.deleted = :false)",
            ['false' => false],
            ['false' => ParameterType::BOOLEAN]
        );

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

    private function copySortOrder(string $tableName, string $hierarchyTableName): void
    {
        $conn = $this->getDbal();
        $table = $conn->quoteIdentifier($tableName);
        $hierarchyTable = $conn->quoteIdentifier($hierarchyTableName);
        $condition = "h.entity_id = $table.id AND h.parent_id = $table.parent_id AND h.deleted = :false AND h.hierarchy_sort_order IS NOT NULL";

        $conn->executeStatement(
            "UPDATE $table SET sort_order = (SELECT h.hierarchy_sort_order FROM $hierarchyTable h WHERE $condition LIMIT 1) WHERE parent_id IS NOT NULL AND EXISTS (SELECT h.id FROM $hierarchyTable h WHERE $condition)",
            ['false' => false],
            ['false' => ParameterType::BOOLEAN]
        );
    }

    private function updateForeignKeys(string $entityName, string $hierarchyTableName, array $entityDefs): void
    {
        $conn = $this->getDbal();
        $schemaManager = $conn->createSchemaManager();
        $hierarchyTable = $conn->quoteIdentifier($hierarchyTableName);

        foreach ($entityDefs as $scope => $scopeDefs) {
            foreach ($scopeDefs['links'] ?? [] as $link => $linkDefs) {
                if (($linkDefs['entity'] ?? null) !== "{$entityName}Hierarchy" || ($linkDefs['type'] ?? null) !== 'belongsTo') {
                    continue;
                }

                $tableName = $this->toUnderScore($scope);
                $columnName = $this->toUnderScore($link) . '_id';
                if (!$schemaManager->tablesExist([$tableName]) || !isset($schemaManager->listTableColumns($tableName)[$columnName])) {
                    continue;
                }

                $table = $conn->quoteIdentifier($tableName);
                $column = $conn->quoteIdentifier($columnName);
                $conn->executeStatement(
                    "UPDATE $table SET $column = (SELECT h.entity_id FROM $hierarchyTable h WHERE h.id = $table.$column) WHERE $column IS NOT NULL"
                );
            }
        }
    }

    private function moveMetadata(string $entityName): void
    {
        $relationEntityName = "{$entityName}Hierarchy";
        $relationFile = self::METADATA_PATH . "/entityDefs/$relationEntityName.json";
        $relationDefs = $this->readJson($relationFile);

        if (!empty($relationDefs['fields']) || !empty($relationDefs['links'])) {
            $file = self::METADATA_PATH . "/entityDefs/$entityName.json";
            $defs = $this->readJson($file);

            foreach (['fields', 'links'] as $type) {
                foreach ($relationDefs[$type] ?? [] as $name => $itemDefs) {
                    if (in_array($name, self::HIERARCHY_FIELDS, true)) {
                        continue;
                    }

                    if ($type === 'fields') {
                        unset($itemDefs['additionalField']);
                        $itemDefs['inheritanceDisabled'] = true;
                    }

                    $defs[$type][$name] = $itemDefs;
                    unset($relationDefs[$type][$name]);
                }

                if (empty($relationDefs[$type])) {
                    unset($relationDefs[$type]);
                }
            }

            $this->writeJson($file, $defs);
            if (empty($relationDefs)) {
                unlink($relationFile);
            } else {
                $this->writeJson($relationFile, $relationDefs);
            }
        }

        foreach (glob(self::METADATA_PATH . '/entityDefs/*.json') ?: [] as $file) {
            $defs = $this->readJson($file);
            $changed = false;
            foreach ($defs['links'] ?? [] as $link => $linkDefs) {
                if (($linkDefs['entity'] ?? null) === $relationEntityName) {
                    $defs['links'][$link]['entity'] = $entityName;
                    $changed = true;
                }
            }

            if ($changed) {
                $this->writeJson($file, $defs);
            }
        }
    }

    private function moveTranslations(string $entityName): void
    {
        $conn = $this->getDbal();
        $prefix = "{$entityName}Hierarchy.";

        $rows = $conn->createQueryBuilder()
            ->select('id', 'code')
            ->from('translation')
            ->where('code LIKE :prefix')
            ->andWhere('deleted = :false')
            ->setParameter('prefix', $prefix . '%')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();

        foreach ($rows as $row) {
            $parts = explode('.', $row['code']);
            if (!str_starts_with($row['code'], $prefix) || count($parts) < 3 || !in_array($parts[1], ['fields', 'tooltips', 'options', 'links'], true) || in_array($parts[2], self::HIERARCHY_FIELDS, true)) {
                continue;
            }

            $code = $entityName . '.' . substr($row['code'], strlen($prefix));

            $exists = $conn->createQueryBuilder()
                ->select('id')
                ->from('translation')
                ->where('code = :code')
                ->setParameter('code', $code)
                ->fetchOne();

            if ($exists !== false) {
                continue;
            }

            $conn->createQueryBuilder()
                ->update('translation')
                ->set('code', ':code')
                ->where('id = :id')
                ->setParameter('code', $code)
                ->setParameter('id', $row['id'])
                ->executeStatement();
        }
    }

    private function updateLayouts(string $entityName): void
    {
        $conn = $this->getDbal();
        $prefix = "{$entityName}Hierarchy__";

        foreach (['layout_list_item', 'layout_row_item'] as $tableName) {
            $rows = $conn->createQueryBuilder()
                ->select('id', 'name')
                ->from($tableName)
                ->where('name LIKE :prefix')
                ->setParameter('prefix', $prefix . '%')
                ->fetchAllAssociative();

            foreach ($rows as $row) {
                $name = substr($row['name'], strlen($prefix));
                if (!str_starts_with($row['name'], $prefix) || in_array($name, self::HIERARCHY_FIELDS, true)) {
                    continue;
                }

                $conn->createQueryBuilder()
                    ->update($tableName)
                    ->set('name', ':name')
                    ->where('id = :id')
                    ->setParameter('name', $name)
                    ->setParameter('id', $row['id'])
                    ->executeStatement();
            }
        }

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

    private function readJson(string $file): array
    {
        if (!file_exists($file)) {
            return [];
        }

        $data = json_decode((string)file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    private function writeJson(string $file, array $data): void
    {
        if (file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
            throw new \Exception("Can't write to the file '$file'");
        }
    }

    private function toUnderScore(string $name): string
    {
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }
}
