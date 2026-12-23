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

final class SetForeignNames implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 1400;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->setForeignNames($metadata);
    }

    private function setForeignNames(array &$data): void
    {
        foreach ($data['entityDefs'] as $scope => $scopeData) {
            if (empty($scopeData['fields'])) {
                continue;
            }

            foreach ($scopeData['fields'] as $fieldName => $fieldData) {
                if (!empty($fieldData['foreignName'])) {
                    $data['entityDefs'][$scope]['links'][$fieldName]['foreignName'] = $fieldData['foreignName'];
                }
            }

            foreach ($scopeData['links'] ?? [] as $linkName => $linkData) {
                if (empty($data['entityDefs'][$scope]['links'][$linkName]['foreignName']) && !empty($linkData['entity'])) {
                    $nameField = $data['scopes'][$linkData['entity']]['nameField'] ?? null;
                    if (!empty($nameField) && !empty($data['entityDefs'][$linkData['entity']]['fields'][$nameField])) {
                        $data['entityDefs'][$scope]['links'][$linkName]['foreignName'] = $nameField;
                    }
                }
            }
        }
    }
}
