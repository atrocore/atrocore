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

use Atro\Core\Metadata\Sources\AbstractCachedMetadataSource;
use Atro\Core\Utils\Util;

class MetadataTemplates extends AbstractCachedMetadataSource
{
    public const DIR = __DIR__ . '/../Core/Templates/Metadata';

    public function getName(): string
    {
        return 'metadata_templates';
    }

    public function load(): array
    {
        $templates = [];
        foreach (Util::scanDir(self::DIR) as $type) {
            foreach (['clientDefs', 'entityDefs', 'scopes'] as $category) {
                $file = self::DIR . "/$type/$category.json";
                if (is_file($file)) {
                    $templates[$type][$category] = json_decode(file_get_contents($file), true) ?? [];
                }
            }
        }

        return $templates;
    }
}
