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

namespace Atro\MetadataPasses;

use Atro\Core\Metadata\CompilationContext;
use Atro\Core\Metadata\Interfaces\MetadataPassInterface;

final class PruneFieldDefinitions implements MetadataPassInterface
{
    private const BOOL_PARAMETERS = [
        'notNull',
        'required',
        'audited',
        'readOnly',
        'unique',
        'index',
        'tooltip',
        'notStorable',
        'emHidden',
        'emDisabled',
        'importDisabled',
        'exportDisabled',
        'massUpdateDisabled',
        'filterDisabled',
        'relationVirtualField',
    ];

    public static function getLoadOrder(): int
    {
        return 11000;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->pruneFieldDefinitions($metadata);
    }

    private function pruneFieldDefinitions(array &$data): void
    {
        foreach ($data['entityDefs'] as $entityType => $entityDefs) {
            if (empty($entityDefs['fields'])) {
                continue;
            }

            foreach ($entityDefs['fields'] as $field => $fieldDefs) {
                if (!isset($fieldDefs['type'])) {
                    unset($data['entityDefs'][$entityType]['fields'][$field]);
                    continue;
                }

                foreach (self::BOOL_PARAMETERS as $param) {
                    if (isset($fieldDefs[$param]) && $fieldDefs[$param] === false) {
                        if ($fieldDefs['type'] === 'bool' && $param === 'notNull') {
                            continue;
                        }
                        unset($data['entityDefs'][$entityType]['fields'][$field][$param]);
                    }
                }
            }
        }
    }
}
