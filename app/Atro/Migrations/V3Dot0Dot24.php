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

class V3Dot0Dot24 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-17 12:00:00');
    }

    public function up(): void
    {
        $columns = [
            'action_execution_log'  => 'entity_id',
            'pending_entity_action' => 'entity_id',
            'action_history_record' => 'target_id',
        ];

        foreach ($columns as $table => $column) {
            if ($this->isPgSQL()) {
                $this->exec("ALTER TABLE $table ALTER COLUMN $column TYPE VARCHAR(255)");
            } else {
                $this->exec("ALTER TABLE $table MODIFY $column VARCHAR(255) DEFAULT NULL");
            }
        }
    }

    private function exec(string $sql): void
    {
        try {
            $this->getPDO()->exec($sql);
        } catch (\Throwable $e) {
        }
    }
}
