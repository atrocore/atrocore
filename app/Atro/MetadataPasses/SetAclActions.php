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
use Atro\Repositories\Role;

final class SetAclActions implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 1900;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->prepareAclActions($metadata);
    }

    private function prepareAclActions(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $scopeDefs) {
            if (empty($scopeDefs['streamDisabled'])) {
                $data['scopes'][$scope]['aclActionLevelListMap']['stream'] = [
                    'all',
                    'no'
                ];
            }

            if (!empty($scopeDefs['hasSubtypes'])) {
                $data['scopes'][$scope]['createDisabled'] = $scopeDefs['createDisabled'] = true;
            }

            $disabledActions = [];
            foreach (['createDisabled' => 'create', 'editDisabled' => 'edit', 'deleteDisabled' => 'delete'] as $key => $action) {
                if ($action === 'create' && !empty($scopeDefs['hasSubtypes'])) {
                    continue;
                }

                if (!empty($scopeDefs[$key])) {
                    $disabledActions[] = $action;
                }
            }

            if (!empty($disabledActions)) {
                $data['scopes'][$scope]['aclActionList'] = array_values(array_diff(
                    $scopeDefs['aclActionList'] ?? Role::ACTIONS,
                    $disabledActions
                ));
            }
        }
    }
}
