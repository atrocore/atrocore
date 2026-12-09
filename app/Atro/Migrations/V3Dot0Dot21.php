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

class V3Dot0Dot21 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-08 19:00:00');
    }

    public function up(): void
    {
        $fromSchema = $this->getCurrentSchema();
        $toSchema = clone $fromSchema;

        if (!$toSchema->hasTable('action_execution_log') || !$toSchema->hasTable('action_execution')) {
            return;
        }

        $table = $toSchema->getTable('action_execution_log');

        $name = 'FK_ACTION_EXECUTION_LOG_ACTION_EXECUTION_ID';
        if ($table->hasForeignKey($name)) {
            return;
        }

        // the logs of the executions deleted permanently before would violate the foreign key
        $this->getDbal()->createQueryBuilder()
            ->delete('action_execution_log')
            ->where('action_execution_id IS NOT NULL')
            ->andWhere('NOT EXISTS (SELECT 1 FROM action_execution ae WHERE ae.id = action_execution_log.action_execution_id)')
            ->executeStatement();

        $table->addForeignKeyConstraint('action_execution', ['action_execution_id'], ['id'], ['onDelete' => 'CASCADE'], $name);
        $table->addIndex(['action_execution_id'], $name);

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }
    }
}
