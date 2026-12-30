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

final class AddAttributeValueEntities implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 1300;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->addAttributesToEntity($metadata);
    }

    private function addAttributesToEntity(array &$metadata): void
    {
        if (empty($metadata['scopes']['Attribute']['type'])) {
            return;
        }

        foreach ($metadata['scopes'] ?? [] as $scope => $scopeDefs) {
            if (!empty($scopeDefs['hasAttribute'])) {
                $entityName = "{$scope}AttributeValue";

                $metadata["entityDefs"][$scope]['fields']["attributesDefs"] = [
                    "type"                        => "jsonObject",
                    "notStorable"                 => true,
                    "layoutDetailDisabled"        => true,
                    "layoutListDisabled"          => true,
                    "layoutRelationshipsDisabled" => true,
                    "layoutNavigationDisabled"    => true,
                    "massUpdateDisabled"          => true,
                    "importDisabled"              => true,
                    "exportDisabled"              => true,
                    "emHidden"                    => true,
                ];

                $metadata["entityDefs"][$entityName] = [
                    "fields"        => [
                        lcfirst($scope)  => [
                            "type"     => "link",
                            "required" => true
                        ],
                        "attribute"      => [
                            "type"     => "link",
                            "required" => true
                        ],
                        "boolValue"      => [
                            "type"    => "bool",
                            "notNull" => false
                        ],
                        "dateValue"      => [
                            "type" => "date"
                        ],
                        "datetimeValue"  => [
                            "type" => "datetime"
                        ],
                        "intValue"       => [
                            "type" => "int"
                        ],
                        "intValue1"      => [
                            "type" => "int"
                        ],
                        "floatValue"     => [
                            "type" => "float"
                        ],
                        "floatValue1"    => [
                            "type" => "float"
                        ],
                        "varcharValue"   => [
                            "type"        => "varchar",
                            "isMultilang" => true
                        ],
                        "textValue"      => [
                            "type"        => "text",
                            "isMultilang" => true
                        ],
                        "referenceValue" => [
                            "type"        => "varchar",
                            "maxLength"   => 50,
                            "isMultilang" => true
                        ],
                        "prefixValue"    => [
                            "type" => "varchar",
                            "len"  => 36
                        ],
                        "jsonValue"      => [
                            "type" => "jsonObject"
                        ]
                    ],
                    "links"         => [
                        lcfirst($scope) => [
                            "type"          => "belongsTo",
                            "entity"        => $scope,
                            "emHidden"      => true,
                            "cascadeDelete" => true
                        ],
                        "attribute"     => [
                            "type"          => "belongsTo",
                            "entity"        => "Attribute",
                            "emHidden"      => true,
                            "cascadeDelete" => true
                        ]
                    ],
                    "uniqueIndexes" => [
                        "unique_relationship" => [
                            Util::toUnderScore(lcfirst($scope)) . "_id",
                            "attribute_id"
                        ]
                    ],
                    "indexes"       => [
                        "boolValue"      => [
                            "columns" => [
                                "bool_value"
                            ]
                        ],
                        "dateValue"      => [
                            "columns" => [
                                "date_value"
                            ]
                        ],
                        "datetimeValue"  => [
                            "columns" => [
                                "datetime_value"
                            ]
                        ],
                        "intValue"       => [
                            "columns" => [
                                "int_value"
                            ]
                        ],
                        "intValue1"      => [
                            "columns" => [
                                "int_value1"
                            ]
                        ],
                        "floatValue"     => [
                            "columns" => [
                                "float_value"
                            ]
                        ],
                        "floatValue1"    => [
                            "columns" => [
                                "float_value1"
                            ]
                        ],
                        "varcharValue"   => [
                            "columns" => [
                                "varchar_value"
                            ]
                        ],
                        "textValue"      => [
                            "columns" => [
                                "text_value"
                            ]
                        ],
                        "referenceValue" => [
                            "columns" => [
                                "reference_value"
                            ]
                        ],
                        "prefixValue"    => [
                            "columns" => [
                                "prefix_value"
                            ]
                        ]
                    ]
                ];
            }
        }
    }
}
