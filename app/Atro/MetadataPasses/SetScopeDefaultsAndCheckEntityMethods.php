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

final class SetScopeDefaultsAndCheckEntityMethods implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 10100;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->removeConflictingEntityMethods($metadata);
        $this->setScopeDefaults($metadata);
    }

    private function removeConflictingEntityMethods(array &$data): void
    {
        foreach ($data['app']['entityMethods'] ?? [] as $name => $method) {
            if (method_exists(\Espo\ORM\Entity::class, $name)) {
                $GLOBALS['log']->error("Entity method '$name' is not registered: the entity class already has a method of this name.");
                unset($data['app']['entityMethods'][$name]);
            }
        }
    }

    private function setScopeDefaults(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $scopeDefs) {
            if (!empty($scopeDefs['emHidden']) || empty($scopeDefs['type'])
                || !in_array(
                    $scopeDefs['type'],
                    ['Base', 'Hierarchy']
                )) {
                $data['scopes'][$scope]['attributesDisabled'] = true;
            }

            if (!empty($scopeDefs['isSystem'])) {
                $systemDisabledKeys = ['attributesDisabled', 'matchingDisabled', 'mergeDisabled', 'selectionDisabled'];
                foreach ($systemDisabledKeys as $key) {
                    if (!isset($data['scopes'][$scope][$key])) {
                        $data['scopes'][$scope][$key] = true;
                    }
                }
            }
        }
    }
}
