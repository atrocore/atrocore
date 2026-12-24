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

use Atro\ConditionTypes\AbstractConditionType;
use Atro\Console\CreateConditionType;
use Atro\Core\Metadata\Sources\Interfaces\LiveMetadataSourceInterface;
use Atro\Core\Utils\Util;

class CustomConditionTypes implements LiveMetadataSourceInterface
{
    public function load(): array
    {
        $fileNames = Util::scanDir(CreateConditionType::DIR);
        sort($fileNames, SORT_STRING);

        $types = [];
        foreach ($fileNames as $fileName) {
            $type = str_replace('.php', '', $fileName);
            $className = "\\CustomConditionTypes\\$type";
            if (is_a($className, AbstractConditionType::class, true)) {
                $types[$type] = [
                    'label'      => $className::getTypeLabel(),
                    'entityName' => $className::getEntityName(),
                    'className'  => $className,
                ];
            }
        }

        return $types;
    }
}
