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

final class SetTextFilterFields implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 2600;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->setTextFilterFields($metadata);
    }

    private function setTextFilterFields(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $scopeDefs) {
            if (!empty($scopeDefs['textFilterFields']) || empty($data['entityDefs'][$scope]['fields'])) {
                continue;
            }

            $data['scopes'][$scope]['textFilterFields'] = ['id'];

            $fieldDefs = $data['entityDefs'][$scope]['fields'];

            foreach (['name', 'description'] as $field) {
                if (isset($fieldDefs[$field]) && empty($fieldDefs[$field]['notStorable']) && empty($fieldDefs[$field]['filterDisabled'])) {
                    $data['scopes'][$scope]['textFilterFields'][] = $field;
                }
            }
        }
    }
}
