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

final class AddHierarchyFields implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 1500;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->prepareHierarchyEntities($metadata);
    }

    private function prepareHierarchyEntities(array &$data): void
    {
        foreach ($data['entityDefs'] as $scope => $scopeData) {
            if (empty($scopeData['fields'])) {
                continue;
            }

            if (!isset($data['scopes'][$scope]['type']) || $data['scopes'][$scope]['type'] !== 'Hierarchy') {
                continue;
            }

            if (empty($data['entityDefs'][$scope]['links']['children'])) {
                continue;
            }

            if (!empty($data['scopes'][$scope]['multiParents'])) {
                $relationEntityName = ucfirst($data['entityDefs'][$scope]['links']['children']['relationName']);

                $data['scopes'][$relationEntityName]['isHierarchyEntity']                = true;
                $data['entityDefs'][$relationEntityName]['fields']['hierarchySortOrder'] = [
                    'type' => 'int'
                ];

                $data['entityDefs'][$scope]['links']['children']['sortField'] = 'hierarchySortOrder';

                $this->addScopesToRelationShip($data, $scope, $relationEntityName, 'parents');
                $this->addScopesToRelationShip($data, $scope, $relationEntityName, 'children');
            } else {
                $data['entityDefs'][$scope]['links']['children']['sortField'] = 'sortOrder';
            }

            if (isset($data['entityDefs'][$scope]['fields']['sortOrder'])) {
                $data['entityDefs'][$scope]['fields']['sortOrder']['matchingIgnore'] = true;
            }

            $data['entityDefs'][$scope]['fields']['routes'] = [
                "type"               => "jsonObject",
                "view"               => "views/fields/hierarchy-routes",
                "protected"          => true,
                "massUpdateDisabled" => true,
                "importDisabled"     => true,
                "emHidden"           => true,
            ];

            if (
                $this->context->getConfig('isInstalled')
                && $this->context->getDatabaseDriver() === 'pdo_pgsql'
            ) {
                $data['entityDefs'][$scope]['indexes']['routes'] = ['columns' => ['routes', 'deleted']];
            }

            $data['entityDefs'][$scope]['fields']['inheritedFields'] = [
                "type"                 => "array",
                "notStorable"          => true,
                "layoutListDisabled"   => true,
                "layoutDetailDisabled" => true,
                "massUpdateDisabled"   => true,
                "filterDisabled"       => true,
                "importDisabled"       => true,
                "exportDisabled"       => true,
                "emHidden"             => true
            ];

            foreach ($scopeData['fields'] as $fieldName => $fieldData) {
                if (empty($fieldData['type'])) {
                    continue 1;
                }

                if (
                    $fieldData['type'] === 'autoincrement'
                    || $this->isOneToOneLink($data['entityDefs'][$scope]['links'][$fieldName] ?? [], $fieldData)
                ) {
                    if (!isset($data['scopes'][$scope]['mandatoryUnInheritedFields'])) {
                        $data['scopes'][$scope]['mandatoryUnInheritedFields'] = [];
                    }
                    $data['scopes'][$scope]['mandatoryUnInheritedFields'][] = $fieldName;
                }
            }
        }
    }

    private function isOneToOneLink(array $linkDefs, array $fieldData): bool
    {
        if (($fieldData['type'] ?? null) !== 'link') {
            return false;
        }

        return ($linkDefs['type'] ?? null) === 'hasOne' || ($linkDefs['relationType'] ?? null) === 'oneToOne';
    }

    private function addScopesToRelationShip(
        array  &$metadata,
        string $scope,
        string $relationEntityName,
        string $relation
    )
    {
        if (empty($metadata['clientDefs'][$scope]['relationshipPanels'])) {
            $metadata['clientDefs'][$scope]['relationshipPanels'] = [
                $relation => []
            ];
        }
        $data = $metadata['clientDefs'][$scope]['relationshipPanels'][$relation];
        if (empty($data)) {
            $metadata['clientDefs'][$scope]['relationshipPanels'][$relation] = [
                "aclScopesList" => [$scope, $relationEntityName]
            ];
        } else {
            $metadata['clientDefs'][$scope]['relationshipPanels'][$relation]["aclScopesList"] = array_merge(
                $data['aclScopesList'] ?? [],
                [$scope, $relationEntityName]
            );
        }
    }
}
