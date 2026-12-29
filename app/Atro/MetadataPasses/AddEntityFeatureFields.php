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

final class AddEntityFeatureFields implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 1000;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->disableFolderMultiParents($metadata);
        $this->prepareHierarchyLinks($metadata);
        $this->addFollowedFilter($metadata);
        $this->addOwnerAndAssignedUser($metadata);
        $this->addTeams($metadata);
        $this->addCreatedAndModified($metadata);
        $this->setUserFieldViews($metadata);
        $this->addBoolFilters($metadata);
        $this->addArchive($metadata);
        $this->addActive($metadata);
        $this->addTree($metadata);
    }

    private function disableFolderMultiParents(array &$data): void
    {
        $data['scopes']['Folder']['multiParents'] = false;
    }

    private function prepareHierarchyLinks(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $scopeDefs) {
            if (($scopeDefs['type'] ?? null) !== 'Hierarchy' || !empty($scopeDefs['primaryEntityId']) || empty($data['entityDefs'][$scope]['fields'])) {
                continue;
            }

            $childrenField = [
                'type'                     => 'linkMultiple',
                'layoutDetailDisabled'     => true,
                'layoutNavigationDisabled' => true,
                'noLoad'                   => true,
                'massUpdateDisabled'       => true,
                'importDisabled'           => true
            ];

            if (!empty($scopeDefs['multiParents'])) {
                $fields = [
                    'parents'  => [
                        'type'                     => 'linkMultiple',
                        'view'                     => 'views/fields/hierarchy-parents',
                        'layoutNavigationDisabled' => true,
                        'noLoad'                   => true
                    ],
                    'children' => $childrenField
                ];
                $links = [
                    'parents'  => [
                        'type'         => 'hasMany',
                        'relationName' => "{$scope}Hierarchy",
                        'foreign'      => 'children',
                        'entity'       => $scope,
                        'midKeys'      => ['parentId', 'entityId']
                    ],
                    'children' => [
                        'type'         => 'hasMany',
                        'relationName' => "{$scope}Hierarchy",
                        'foreign'      => 'parents',
                        'entity'       => $scope,
                        'midKeys'      => ['entityId', 'parentId']
                    ]
                ];
                $absent = 'parent';
            } else {
                $fields = [
                    'parent'   => [
                        'type'                     => 'link',
                        'view'                     => 'views/fields/hierarchy-parent',
                        'layoutNavigationDisabled' => true
                    ],
                    'children' => $childrenField
                ];
                $links = [
                    'parent'   => [
                        'type'    => 'belongsTo',
                        'foreign' => 'children',
                        'entity'  => $scope
                    ],
                    'children' => [
                        'type'    => 'hasMany',
                        'foreign' => 'parent',
                        'entity'  => $scope
                    ]
                ];
                $absent = 'parents';

                $relationEntityName = "{$scope}Hierarchy";
                foreach ($data['entityDefs'][$relationEntityName]['fields'] ?? [] as $field => $fieldDefs) {
                    unset($fieldDefs['additionalField']);
                    $fieldDefs['inheritanceDisabled'] = true;
                    $data['entityDefs'][$scope]['fields'][$field] = array_merge($fieldDefs, $data['entityDefs'][$scope]['fields'][$field] ?? []);
                }
                unset($data['entityDefs'][$relationEntityName], $data['scopes'][$relationEntityName], $data['clientDefs'][$relationEntityName]);
            }

            $structuralKeys = array_flip(['type', 'relationName', 'foreign', 'entity', 'midKeys']);

            foreach ($fields as $field => $fieldDefs) {
                $current = $data['entityDefs'][$scope]['fields'][$field] ?? [];
                unset($current['type']);
                $data['entityDefs'][$scope]['fields'][$field] = array_merge($fieldDefs, $current);
            }

            foreach ($links as $link => $linkDefs) {
                $current = array_diff_key($data['entityDefs'][$scope]['links'][$link] ?? [], $structuralKeys);
                $data['entityDefs'][$scope]['links'][$link] = array_merge($current, $linkDefs);
            }

            unset($data['entityDefs'][$scope]['fields'][$absent], $data['entityDefs'][$scope]['links'][$absent]);
        }
    }

    private function addFollowedFilter(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $scopeDefs) {
            if (!empty($scopeDefs['stream'])) {
                $data['clientDefs'][$scope]['boolFilterList'][] = 'onlyFollowed';
            }
        }
    }

    private function addOwnerAndAssignedUser(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $scopeDefs) {
            foreach (['hasOwner' => 'ownerUser', 'hasAssignedUser' => 'assignedUser'] as $param => $field) {
                if (empty($scopeDefs[$param])) {
                    continue;
                }

                $data['entityDefs'][$scope]['fields'][$field]['type'] ??= 'link';
                $data['entityDefs'][$scope]['fields'][$field]['view'] ??= 'views/fields/owner-user';
                $data['entityDefs'][$scope]['links'][$field]['type'] ??= 'belongsTo';
                $data['entityDefs'][$scope]['links'][$field]['entity'] ??= 'User';
            }
        }
    }

    private function addTeams(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $scopeDefs) {
            if (empty($scopeDefs['hasTeam'])) {
                continue;
            }

            $data['entityDefs'][$scope]['fields']['teams']['type'] ??= 'linkMultiple';
            $data['entityDefs'][$scope]['fields']['teams']['view'] ??= 'views/fields/teams';
            $data['entityDefs'][$scope]['links']['teams']['type'] ??= 'hasMany';
            $data['entityDefs'][$scope]['links']['teams']['entity'] ??= 'Team';
            $data['entityDefs'][$scope]['links']['teams']['relationName'] ??= 'EntityTeam';
            $data['entityDefs'][$scope]['links']['teams']['layoutRelationshipsDisabled'] ??= true;
        }
    }

    private function addCreatedAndModified(array &$data): void
    {
        foreach (array_keys($data['scopes']) as $scope) {
            if (empty($data['entityDefs'][$scope]['fields'])) {
                continue;
            }

            $data['entityDefs'][$scope]['fields']['created'] = [
                'type'                => 'datetime',
                'view'                => 'views/fields/created-at-with-user',
                'notStorable'         => true,
                'readOnly'            => true,
                'ignoreViewForSearch' => true,
                'massUpdateDisabled'  => true,
                'filterDisabled'      => true,
                'exportDisabled'      => true,
                'importDisabled'      => true,
                'emHidden'            => true,
                'openApiDisabled'     => true
            ];

            $data['entityDefs'][$scope]['fields']['modified'] = [
                'type'                => 'datetime',
                'view'                => 'views/fields/modified-at-with-user',
                'notStorable'         => true,
                'readOnly'            => true,
                'ignoreViewForSearch' => true,
                'massUpdateDisabled'  => true,
                'filterDisabled'      => true,
                'exportDisabled'      => true,
                'importDisabled'      => true,
                'emHidden'            => true,
                'openApiDisabled'     => true
            ];
        }
    }

    private function setUserFieldViews(array &$data): void
    {
        foreach (array_keys($data['scopes']) as $scope) {
            if (empty($data['entityDefs'][$scope]['fields'])) {
                continue;
            }

            foreach ($data['entityDefs'][$scope]['fields'] as $field => $fieldDefs) {
                if (
                    !empty($fieldDefs['type']) && $fieldDefs['type'] === 'link'
                    && !empty($data['entityDefs'][$scope]['links'][$field]['entity'])
                    && $data['entityDefs'][$scope]['links'][$field]['entity'] === 'User'
                    && empty($data['entityDefs'][$scope]['links'][$field]['view'])
                ) {
                    $data['entityDefs'][$scope]['fields'][$field]['view'] = 'views/fields/user-with-avatar';
                }

                if (
                    in_array($field, ['createdAt', 'modifiedAt'])
                    && !empty($data['entityDefs'][$scope]['fields'][$field]['showUser'])
                    && empty($data['entityDefs'][$scope]['fields'][$field]['view'])
                ) {
                    $data['entityDefs'][$scope]['fields'][$field]['view']                = 'views/fields/datetime-with-user';
                    $data['entityDefs'][$scope]['fields'][$field]['ignoreViewForSearch'] = true;
                }
            }
        }
    }

    private function addBoolFilters(array &$data): void
    {
        foreach ($data['scopes'] as $entity => $defs) {
            if (empty($defs['type'])) {
                continue;
            }

            $entityDefs = $data['entityDefs'][$entity] ?? null;
            if (empty($entityDefs)) {
                continue;
            }

            $data['clientDefs'][$entity]['boolFilterList'][]       = 'fieldsFilter';
            $data['clientDefs'][$entity]['hiddenBoolFilterList'][] = 'fieldsFilter';

            if (isset($entityDefs['fields']['isActive']['type']) && $entityDefs['fields']['isActive']['type'] == 'bool') {
                $data['clientDefs'][$entity]['boolFilterList'][] = 'onlyActive';
            }

            $data['clientDefs'][$entity]['boolFilterList'][] = 'onlyDeleted';

            if (empty($defs['bookmarkDisabled'])) {
                $data['clientDefs'][$entity]['boolFilterList'][]     = 'onlyBookmarked';
                $data['clientDefs'][$entity]['treeScopes'][]         = 'Bookmark';
                $data['entityDefs'][$entity]['fields']['bookmarkId'] = [
                    "type"                 => "varchar",
                    "notStorable"          => true,
                    "layoutListDisabled"   => true,
                    "layoutDetailDisabled" => true,
                    "massUpdateDisabled"   => true,
                    "filterDisabled"       => true,
                    "exportDisabled"       => true,
                    "importDisabled"       => true,
                    "emHidden"             => true
                ];
            }
        }
    }

    private function addArchive(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $row) {
            if (!empty($row['hasArchive'])) {
                $data['entityDefs'][$scope]['fields']['isArchived']['type']    = 'bool';
                $data['entityDefs'][$scope]['fields']['isArchived']['notNull'] = true;
                $data['clientDefs'][$scope]['boolFilterList'][]                = 'onlyArchived';
                $data['clientDefs'][$scope]['boolFilterList'][]                = 'withArchived';
            }
        }
    }

    private function addActive(array &$data): void
    {
        foreach ($data['scopes'] as $scope => $row) {
            if (!empty($row['hasActive']) && empty($row['isActiveUnavailable'])) {
                $data['entityDefs'][$scope]['fields']['isActive']['type'] = 'bool';
                $data['clientDefs'][$scope]['boolFilterList'][]           = 'onlyActive';
                $data['clientDefs'][$scope]['boolFilterList'][]           = 'notActive';
            }
        }
    }

    private function addTree(array &$data): void
    {
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (empty($scopeDefs['hasTree']) || ($scopeDefs['type'] ?? null) !== 'Base' || empty($data['entityDefs'][$scope]['fields'])) {
                continue;
            }

            $data['entityDefs'][$scope]['fields']['parent'] = [
                'type'                     => 'link',
                'layoutNavigationDisabled' => true,
            ];
            $data['entityDefs'][$scope]['fields']['children'] = [
                'type'                     => 'linkMultiple',
                'noLoad'                   => true,
                'layoutDetailDisabled'     => true,
                'layoutNavigationDisabled' => true,
                'massUpdateDisabled'       => true,
                'importDisabled'           => true,
            ];

            $data['entityDefs'][$scope]['links']['parent'] = [
                'type'    => 'belongsTo',
                'entity'  => $scope,
                'foreign' => 'children',
            ];
            $data['entityDefs'][$scope]['links']['children'] = [
                'type'    => 'hasMany',
                'entity'  => $scope,
                'foreign' => 'parent',
            ];
        }
    }
}
