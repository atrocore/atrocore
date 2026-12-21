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
use Atro\Core\Utils\Database\DBAL\Schema\Converter;
use Atro\Core\Utils\Util;
use Doctrine\DBAL\Schema\Table;

class V3Dot1Dot3 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-20 18:00:00');
    }

    public function up(): void
    {
        $schema = $this->getCurrentSchema();

        foreach (glob('data/metadata/entityDefs/*.json') ?: [] as $file) {
            $entityName = basename($file, '.json');
            $tableName = Util::toUnderScore(lcfirst($entityName));
            if (!$schema->hasTable($tableName)) {
                continue;
            }

            $table = $schema->getTable($tableName);
            $entityDefs = @json_decode(file_get_contents($file), true);

            foreach ($entityDefs['fields'] ?? [] as $field => $fieldDefs) {
                $columnName = Util::toUnderScore($field);
                if (
                    empty($fieldDefs['isSlug'])
                    || !empty($fieldDefs['unique'])
                    || !$table->hasColumn($columnName)
                    || $this->hasIndexStartingWith($table, $columnName)
                ) {
                    continue;
                }

                $indexName = Converter::generateIndexName($entityName, $columnName);
                $columns = $table->hasColumn('deleted') ? "$columnName, deleted" : $columnName;

                $this->exec("CREATE INDEX $indexName ON $tableName ($columns)");
            }
        }
    }

    private function hasIndexStartingWith(Table $table, string $columnName): bool
    {
        foreach ($table->getIndexes() as $index) {
            if (($index->getColumns()[0] ?? null) === $columnName) {
                return true;
            }
        }

        return false;
    }

    private function exec(string $sql): void
    {
        try {
            $this->getPDO()->exec($sql);
        } catch (\Throwable $e) {
        }
    }
}
