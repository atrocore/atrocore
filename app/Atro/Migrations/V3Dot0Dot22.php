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

class V3Dot0Dot22 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-09 12:00:00');
    }

    public function up(): void
    {
        if (!$this->hasDerivatives()) {
            return;
        }

        // the one-to-one links of the derivatives, that were overwritten by another link to the same entity, need their columns
        $this->rebuild();
    }

    protected function hasDerivatives(): bool
    {
        $dir = 'data/metadata/scopes';

        if (!is_dir($dir)) {
            return false;
        }

        foreach (scandir($dir) as $item) {
            if (!str_ends_with($item, '.json')) {
                continue;
            }

            $content = @json_decode(file_get_contents($dir . '/' . $item), true);
            if (!empty($content['primaryEntityId'])) {
                return true;
            }
        }

        return false;
    }
}
