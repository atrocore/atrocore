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

namespace Atro\Migrations;

use Atro\Core\Migration\Base;

class V3Dot0Dot27 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-29 18:00:00');
    }

    public function up(): void
    {
        $fromSchema = $this->getCurrentSchema();
        $toSchema = clone $fromSchema;

        foreach (['attribute_type_file', 'attribute_type_link'] as $tableName) {
            if ($toSchema->hasTable($tableName) && !$toSchema->getTable($tableName)->hasColumn('is_multilang')) {
                $toSchema->getTable($tableName)->addColumn('is_multilang', 'boolean', ['default' => false, 'notnull' => true]);
            }
        }

        foreach ($toSchema->getTables() as $table) {
            if (!str_ends_with($table->getName(), '_attribute_value') || !$table->hasColumn('reference_value')) {
                continue;
            }

            foreach ($this->getConfig()->get('inputLanguageList', []) as $code) {
                $column = 'reference_value_' . strtolower($code);
                if (!$table->hasColumn($column)) {
                    $table->addColumn($column, 'string', ['length' => 255, 'notnull' => false]);
                }
            }
        }

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }
    }
}
