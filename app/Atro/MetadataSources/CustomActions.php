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

namespace Atro\MetadataSources;

use Atro\Console\CreateAction;
use Atro\Core\ActionTypes\AbstractAction;
use Atro\Core\ActionTypes\AbstractBulkAction;
use Atro\Core\Metadata\Sources\Interfaces\LiveMetadataSourceInterface;
use Atro\Core\Utils\Util;

class CustomActions implements LiveMetadataSourceInterface
{
    public function load(): array
    {
        $actions = [];
        foreach ($this->getFileNames() as $fileName) {
            $name = str_replace('.php', '', $fileName);
            $className = '\\CustomActions\\' . $name;
            if (!class_exists($className) || !is_a($className, AbstractAction::class, true)) {
                continue;
            }

            $actions[$name] = [
                'className'   => $className,
                'bulk'        => is_a($className, AbstractBulkAction::class, true),
                'typeLabel'   => $className::getTypeLabel(),
                'name'        => $className::getName(),
                'description' => $className::getDescription(),
            ];
        }

        return $actions;
    }

    private function getFileNames(): array
    {
        $fileNames = array_values(array_filter(Util::scanDir(CreateAction::DIR), fn(string $fileName) => (bool)preg_match('/\.php$/i', $fileName)));
        sort($fileNames, SORT_STRING);

        return $fileNames;
    }
}
