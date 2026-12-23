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
use Atro\Core\Utils\Util;

final class BuildAssociatedRecordEntities implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 2200;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->addAssociateToEntity($metadata);
    }

    private function addAssociateToEntity(array &$data): void
    {
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (!empty($scopeDefs['hasAssociate'])) {
                $relationName = "Associated$scope";

                $data['scopes'][$relationName]['associatesForEntity'] = $scope;

                $defs                              = [
                    "fields"        => [
                        "association"             => [
                            "type"            => "link",
                            "required"        => true,
                            "view"            => "views/associated-record/fields/association",
                            "tooltip"         => true,
                            "additionalField" => true,
                        ],
                        "associatingItem"         => [
                            "required"      => true,
                            "type"          => "link",
                            "relationField" => true,
                            "view"          => "views/associated-record/fields/associating-item"
                        ],
                        "associatedItem"          => [
                            "required"      => false,
                            "type"          => "link",
                            "relationField" => true,
                            "view"          => "views/associated-record/fields/associated-item",
                        ],
                        "associatedItems"         => [
                            "type"                      => "linkMultiple",
                            "entity"                    => $scope,
                            "view"                      => "views/associated-record/fields/associated-items",
                            "noLoad"                    => true,
                            "notStorable"               => true,
                            "layoutListDisabled"        => true,
                            "layoutListSmallDisabled"   => true,
                            "layoutDetailDisabled"      => true,
                            "layoutDetailSmallDisabled" => true,
                            "layoutMassUpdateDisabled"  => true,
                            "filterDisabled"            => true,
                            "exportDisabled"            => true,
                            "importDisabled"            => true,
                            "emHidden"                  => true
                        ],
                        "reverseAssociation"      => [
                            "type"           => "link",
                            "notStorable"    => true,
                            "entity"         => "Association",
                            "view"           => "views/associated-record/fields/reverse-association",
                            "filterDisabled" => true
                        ],
                        "reverseAssociated$scope" => [
                            "type"                      => "link",
                            "readOnly"                  => true,
                            "layoutListDisabled"        => true,
                            "layoutListSmallDisabled"   => true,
                            "layoutDetailDisabled"      => true,
                            "layoutDetailSmallDisabled" => true,
                            "layoutMassUpdateDisabled"  => true,
                            "filterDisabled"            => true,
                            "exportDisabled"            => true,
                            "importDisabled"            => true,
                            "emHidden"                  => true
                        ],
                        "associateEverything"     => [
                            "type"                     => "bool",
                            "view"                     => "views/associated-record/fields/associate-everything",
                            "notStorable"              => true,
                            "layoutListDisabled"       => true,
                            "layoutListSmallDisabled"  => true,
                            "layoutMassUpdateDisabled" => true,
                            "filterDisabled"           => true,
                            "exportDisabled"           => true,
                            "importDisabled"           => true,
                            "emHidden"                 => true
                        ],
                        "sorting"                 => [
                            "type"            => "int",
                            "additionalField" => true
                        ]
                    ],
                    "links"         => [
                        "association"             => [
                            "type"   => "belongsTo",
                            "entity" => "Association"
                        ],
                        "associatingItem"         => [
                            "type"    => "belongsTo",
                            "foreign" => "associatedItemRelation",
                            "entity"  => $scope
                        ],
                        "associatedItem"          => [
                            "type"    => "belongsTo",
                            "foreign" => "associatingItemRelation",
                            "entity"  => $scope
                        ],
                        "reverseAssociated$scope" => [
                            "type"   => "belongsTo",
                            "entity" => $relationName,
                        ]
                    ],
                    "uniqueIndexes" => [
                        "unique_relation" => [
                            "deleted",
                            "association_id",
                            "associating_item_id",
                            "associated_item_id"
                        ]
                    ]
                ];
                $data['entityDefs'][$relationName] = Util::merge($data['entityDefs'][$relationName] ?? [], $defs);

                $data['clientDefs'][$relationName] = array_merge($data['clientDefs'][$relationName] ?? [], [
                    "quickCreate"           => true,
                    "modalFullFormDisabled" => true,
                    "quickCreateOptions"    => [
                        "fullFormDisabled" => true
                    ],
                    "iconClass"             => "package",
                    "disabledMassActions"   => [
                        "merge"
                    ],
                    "boolFilterList"        => [
                        "onlyMy"
                    ],
                    "recordViews"           => [
                        'editSmall' => 'views/associated-record/record/edit-small'
                    ]
                ]);

                $additionalScopeDefs = [
                    "fields" => [
                        "associatedItemRelations"  => [
                            "type"                     => "linkMultiple",
                            "layoutDetailDisabled"     => true,
                            "layoutListDisabled"       => true,
                            "layoutNavigationDisabled" => true,
                            "massUpdateDisabled"       => true,
                            "filterDisabled"           => false,
                            "noLoad"                   => true,
                            "importDisabled"           => true,
                            "exportDisabled"           => false
                        ],
                        "associatingItemRelations" => [
                            "type"                     => "linkMultiple",
                            "layoutDetailDisabled"     => true,
                            "layoutListDisabled"       => true,
                            "layoutNavigationDisabled" => true,
                            "massUpdateDisabled"       => true,
                            "filterDisabled"           => false,
                            "noLoad"                   => true,
                            "exportDisabled"           => false,
                            "importDisabled"           => true
                        ],
                        "associatedItems"          => [
                            "type"                     => "linkMultiple",
                            "layoutDetailDisabled"     => true,
                            "layoutListDisabled"       => true,
                            "layoutNavigationDisabled" => true,
                            "massUpdateDisabled"       => true,
                            "filterDisabled"           => false,
                            "noLoad"                   => true,
                            "importDisabled"           => true,
                            "exportDisabled"           => false
                        ],
                        "associatingItems"         => [
                            "type"                     => "linkMultiple",
                            "layoutDetailDisabled"     => true,
                            "layoutListDisabled"       => true,
                            "layoutNavigationDisabled" => true,
                            "massUpdateDisabled"       => true,
                            "filterDisabled"           => false,
                            "noLoad"                   => true,
                            "exportDisabled"           => false,
                            "importDisabled"           => true
                        ]
                    ],
                    "links"  => [
                        "associatedItems"          => [
                            "type"                => "hasMany",
                            "relationName"        => $relationName,
                            "entity"              => $scope,
                            "isAssociateRelation" => true,
                            "sortField"           => "sorting",
                            "midKeys"             => [
                                "associatingItemId",
                                "associatedItemId"
                            ],
                            "disableMassRelation" => true
                        ],
                        "associatingItems"         => [
                            "type"                        => "hasMany",
                            "relationName"                => $relationName,
                            "entity"                      => $scope,
                            "layoutRelationshipsDisabled" => false,
                            "midKeys"                     => [
                                "associatedItemId",
                                "associatingItemId"
                            ],
                            "disableMassRelation"         => true
                        ],
                        "associatedItemRelations"  => [
                            "type"                        => "hasMany",
                            "foreign"                     => "associatingItem",
                            "entity"                      => $relationName,
                            "layoutRelationshipsDisabled" => true,
                            "isMainAssociateRelation"     => true,
                            "addRelationCustomDefs"       => [
                                "link"   => "associatedItems",
                                "entity" => $scope
                            ]
                        ],
                        "associatingItemRelations" => [
                            "type"                        => "hasMany",
                            "foreign"                     => "associatedItem",
                            "entity"                      => $relationName,
                            "layoutRelationshipsDisabled" => true,
                            "isRelatedAssociateRelation"  => true,
                            "disableMassRelation"         => true
                        ]
                    ]
                ];

                $data['entityDefs'][$scope] = Util::merge($data['entityDefs'][$scope] ?? [], $additionalScopeDefs);

                $data['clientDefs'][$scope]['relationshipPanels']["associatedItems"] = array_merge($data['clientDefs'][$scope]['relationshipPanels']["associatedItems"] ?? [], [
                    "view"          => "views/record/panels/associated-records",
                    "sortBy"        => Util::toUnderScore(lcfirst($relationName)) . '_mm.sorting',
                    "asc"           => true,
                    "aclScopesList" => ['Association', $scope]
                ]);

                $data['clientDefs'][$scope]['relationshipPanels']["associatingItems"] = array_merge($data['clientDefs'][$scope]['relationshipPanels']["associatingItems"] ?? [], [
                    "view"          => "views/record/panels/related-records",
                    "create"        => false,
                    "sortBy"        => Util::toUnderScore(lcfirst($relationName)) . '_mm.sorting',
                    "asc"           => true,
                    "aclScopesList" => ['Association', $scope]
                ]);
            }
        }
    }
}
