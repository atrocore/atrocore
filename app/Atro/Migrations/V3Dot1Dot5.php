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

class V3Dot1Dot5 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-23 12:00:00');
    }

    public function up(): void
    {
        $schemaManager = $this->getDbal()->createSchemaManager();

        $tableNames = [];
        foreach ($schemaManager->listTableNames() as $tableName) {
            $columns = $schemaManager->listTableColumns($tableName);
            if (!isset($columns['routes'])) {
                continue;
            }

            if (isset($columns['parent_id']) || $schemaManager->tablesExist([$tableName . '_hierarchy'])) {
                $tableNames[] = $tableName;
            }
        }

        if (empty($tableNames)) {
            return;
        }

        $this->dropRoutesColumns($tableNames);

        $entities = [];
        foreach ($tableNames as $tableName) {
            $entities[] = str_replace(' ', '', ucwords(str_replace('_', ' ', $tableName)));
        }

        $this->deleteLayoutItems($entities);
    }

    private function dropRoutesColumns(array $tableNames): void
    {
        $fromSchema = $this->getCurrentSchema();
        $toSchema = clone $fromSchema;

        foreach ($tableNames as $tableName) {
            $table = $toSchema->getTable($tableName);

            foreach ($table->getIndexes() as $index) {
                if (in_array('routes', $index->getColumns(), true)) {
                    $table->dropIndex($index->getName());
                }
            }

            $table->dropColumn('routes');
        }

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }
    }

    private function deleteLayoutItems(array $entities): void
    {
        $conn = $this->getDbal();

        $layoutsIds = $conn->createQueryBuilder()
            ->select('id')
            ->from('layout')
            ->where('entity IN (:entities)')
            ->setParameter('entities', $entities, $conn::PARAM_STR_ARRAY)
            ->fetchFirstColumn();

        if (empty($layoutsIds)) {
            return;
        }

        $conn->createQueryBuilder()
            ->delete('layout_list_item')
            ->where('name = :name')
            ->andWhere('layout_id IN (:layoutsIds)')
            ->setParameter('name', 'routes')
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
                ->delete('layout_row_item')
                ->where('name = :name')
                ->andWhere('section_id IN (:sectionsIds)')
                ->setParameter('name', 'routes')
                ->setParameter('sectionsIds', $sectionsIds, $conn::PARAM_STR_ARRAY)
                ->executeStatement();
        }
    }
}
