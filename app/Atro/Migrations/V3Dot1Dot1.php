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

class V3Dot1Dot1 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-16 12:00:00');
    }

    public function up(): void
    {
        if ($this->isPgSQL()) {
            $this->exec("ALTER TABLE consolidation ADD grouping VARCHAR(255) DEFAULT 'byMatching'");
            $this->exec("ALTER TABLE consolidation ADD use_consolidation_script BOOLEAN DEFAULT 'true' NOT NULL");
        } else {
            $this->exec("ALTER TABLE consolidation ADD grouping VARCHAR(255) DEFAULT 'byMatching'");
            $this->exec("ALTER TABLE consolidation ADD use_consolidation_script TINYINT(1) DEFAULT '1' NOT NULL");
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
