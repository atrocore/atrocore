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

final class PrepareFieldTypes implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 1700;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->prepareRanges($metadata);
        $this->prepareUnitsAndPrefixes($metadata);
        $this->prepareScriptFields($metadata);
        $this->prepareDropdownFields($metadata);
    }

    private function prepareRanges(array &$data): void
    {
        foreach ($data['entityDefs'] as $entity => $entityDefs) {
            if (empty($entityDefs['fields'])) {
                continue 1;
            }
            foreach ($entityDefs['fields'] as $field => $fieldDefs) {
                if (empty($fieldDefs['type']) || !in_array($fieldDefs['type'], ['rangeInt', 'rangeFloat'])) {
                    continue;
                }

                if (!empty($fieldDefs['unique'])) {
                    $data['entityDefs'][$entity]['uniqueIndexes']['unique_' . $field] = [
                        'deleted',
                        Util::toUnderScore($field) . '_from',
                        Util::toUnderScore($field) . '_to'
                    ];
                }

                if (!empty($fieldDefs['index'])) {
                    $data['entityDefs'][$entity]['indexes'][$field] = [
                        "columns" => [
                            'deleted',
                            Util::toUnderScore($field) . '_from',
                            Util::toUnderScore($field) . '_to'
                        ]
                    ];
                }

                $data['entityDefs'][$entity]['fields'][$field]['filterDisabled'] = true;
                $data['entityDefs'][$entity]['fields'][$field]['notStorable']    = true;
                $data['entityDefs'][$entity]['fields'][$field]['exportDisabled'] = true;
                $data['entityDefs'][$entity]['fields'][$field]['importDisabled'] = true;

                $fieldFrom = $field . 'From';
                $fieldTo   = $field . 'To';

                $data['entityDefs'][$entity]['fields'][$fieldFrom]['mainField'] = $field;
                $data['entityDefs'][$entity]['fields'][$fieldTo]['mainField']   = $field;
                $data['entityDefs'][$entity]['fields'][$fieldFrom]['required']  = !empty($fieldDefs['required']);
                $data['entityDefs'][$entity]['fields'][$fieldTo]['required']    = !empty($fieldDefs['required']);
                $data['entityDefs'][$entity]['fields'][$fieldFrom]['readOnly']  = !empty($fieldDefs['readOnly']);
                $data['entityDefs'][$entity]['fields'][$fieldTo]['readOnly']    = !empty($fieldDefs['readOnly']);
                $data['entityDefs'][$entity]['fields'][$fieldFrom]['protected'] = !empty($fieldDefs['protected']);
                $data['entityDefs'][$entity]['fields'][$fieldTo]['protected']   = !empty($fieldDefs['protected']);
                if (isset($fieldDefs['defaultFrom'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldFrom]['default'] = $fieldDefs['defaultFrom'];
                }
                if (isset($fieldDefs['defaultTo'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldTo]['default'] = $fieldDefs['defaultTo'];
                }
                if (isset($fieldDefs['minFrom'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldFrom]['min'] = $fieldDefs['minFrom'];
                }
                if (isset($fieldDefs['minTo'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldTo]['min'] = $fieldDefs['minTo'];
                }
                if (isset($fieldDefs['maxFrom'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldFrom]['max'] = $fieldDefs['maxFrom'];
                }
                if (isset($fieldDefs['maxTo'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldTo]['max'] = $fieldDefs['maxTo'];
                }

                if (!empty($fieldDefs['index'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldFrom]['index'] = true;
                    $data['entityDefs'][$entity]['fields'][$fieldTo]['index']   = true;
                }

                if ($fieldDefs['type'] === 'rangeFloat' && isset($fieldDefs['amountOfDigitsAfterComma'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldFrom]['amountOfDigitsAfterComma'] = $fieldDefs['amountOfDigitsAfterComma'];
                    $data['entityDefs'][$entity]['fields'][$fieldTo]['amountOfDigitsAfterComma']   = $fieldDefs['amountOfDigitsAfterComma'];
                }

                if (!empty($data['entityDefs'][$entity]['fields'][$field]['conditionalProperties'])) {
                    $data['entityDefs'][$entity]['fields'][$fieldFrom]['conditionalProperties'] = $data['entityDefs'][$entity]['fields'][$field]['conditionalProperties'];
                    $data['entityDefs'][$entity]['fields'][$fieldTo]['conditionalProperties']   = $data['entityDefs'][$entity]['fields'][$field]['conditionalProperties'];
                }
            }
        }
    }

    private function prepareUnitsAndPrefixes(array &$data): void
    {
        foreach ($data['entityDefs'] as $entityType => $entityDefs) {
            if (empty($entityDefs['fields'])) {
                continue 1;
            }
            foreach ($entityDefs['fields'] as $field => $fieldDefs) {
                $hasMeasure = !empty($fieldDefs['measureId']);
                $hasPrefix  = !empty($fieldDefs['prefixEnabled']);

                if (!$hasMeasure && !$hasPrefix) {
                    continue;
                }
                if (!empty($fieldDefs['relationVirtualField'])) {
                    continue;
                }
                if (empty($fieldDefs['type'])
                    || !in_array(
                        $fieldDefs['type'],
                        ['int', 'float', 'rangeInt', 'rangeFloat', 'varchar']
                    )) {
                    continue;
                }

                if ($hasMeasure && in_array($fieldDefs['type'], ['rangeInt', 'rangeFloat'])) {
                    $data['entityDefs'][$entityType]['fields'][$field . 'From']['measureId'] = $fieldDefs['measureId'];
                    $data['entityDefs'][$entityType]['fields'][$field . 'To']['measureId']   = $fieldDefs['measureId'];
                    $notStorable                                                             = !empty($data['entityDefs'][$entityType]['fields'][$field . 'From']['notStorable']);
                } else {
                    $notStorable = !empty($fieldDefs['notStorable']);
                }

                if ($hasMeasure) {
                    $unitFieldName                                             = $field . 'Unit';
                    $data['entityDefs'][$entityType]['fields'][$unitFieldName] = [
                        "type"        => "link",
                        "view"        => "views/fields/unit-link",
                        "measureId"   => $fieldDefs['measureId'],
                        "default"     => $fieldDefs['defaultUnit'] ?? null,
                        "unitIdField" => true,
                        "mainField"   => $field,
                        "required"    => !empty($fieldDefs['required']),
                        "readOnly"    => !empty($fieldDefs['readOnly']),
                        "protected"   => !empty($fieldDefs['protected']),
                        "notStorable" => $notStorable,
                        "emHidden"    => true
                    ];

                    if (isset($fieldDefs['multilangLocale'])) {
                        $data['entityDefs'][$entityType]['fields'][$unitFieldName]['multilangLocale'] = $fieldDefs['multilangLocale'];
                    }

                    $data['entityDefs'][$entityType]['links'][$unitFieldName] = [
                        "type"                        => "belongsTo",
                        "entity"                      => "Unit",
                        "skipOrmDefs"                 => $notStorable,
                        'layoutRelationshipsDisabled' => true,
                    ];

                    if ($visibleLogic = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['visible'] ?? null) {
                        $data['entityDefs'][$entityType]['fields'][$unitFieldName]['conditionalProperties']['visible'] = $visibleLogic;
                    }

                    if ($readOnly = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['readOnly'] ?? null) {
                        $data['entityDefs'][$entityType]['fields'][$unitFieldName]['conditionalProperties']['readOnly'] = $readOnly;
                    }

                    if ($requireLogic = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['required'] ?? null) {
                        $data['entityDefs'][$entityType]['fields'][$unitFieldName]['conditionalProperties']['required'] = $requireLogic;
                    }

                    if ($protected = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['protected'] ?? null) {
                        $data['entityDefs'][$entityType]['fields'][$unitFieldName]['conditionalProperties']['protected'] = $protected;
                    }

                    if (in_array($fieldDefs['type'], ['int', 'float', 'varchar'])) {
                        $virtualFieldName                                                = 'combined' . ucfirst($field);
                        $data['entityDefs'][$entityType]['fields'][$field]['labelField'] = $virtualFieldName;
                        $data['entityDefs'][$entityType]['fields'][$virtualFieldName]    = [
                            "type"               => "varchar",
                            "notStorable"        => true,
                            "view"               => "views/fields/combined-{$fieldDefs['type']}",
                            "measureId"          => $fieldDefs['measureId'],
                            "prefixEnabled"      => $hasPrefix,
                            "mainField"          => $field,
                            "combinedField"      => true,
                            "required"           => false,
                            "filterDisabled"     => $fieldDefs['type'] === 'varchar',
                            "massUpdateDisabled" => true,
                            "importDisabled"     => true,
                            "emHidden"           => true
                        ];

                        if ($visibleLogic = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['visible'] ?? null) {
                            $data['entityDefs'][$entityType]['fields'][$virtualFieldName]['conditionalProperties']['visible'] = $visibleLogic;
                        }

                        if ($readOnly = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['readOnly'] ?? null) {
                            $data['entityDefs'][$entityType]['fields'][$virtualFieldName]['conditionalProperties']['readOnly'] = $readOnly;
                        }

                        if ($requireLogic = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['required'] ?? null) {
                            $data['entityDefs'][$entityType]['fields'][$virtualFieldName]['conditionalProperties']['required'] = $requireLogic;
                        }
                    } else {
                        $data['entityDefs'][$entityType]['fields'][$field]['combinedField'] = true;
                    }

                    foreach (
                        in_array($fieldDefs['type'], ['int', 'float', 'varchar'])
                            ? [$field]
                            : [$field . 'From', $field . 'To'] as $v
                    ) {
                        $data['entityDefs'][$entityType]['fields'][$v . 'AllUnits'] = [
                            "type"                 => "jsonObject",
                            "notStorable"          => true,
                            "mainField"            => $field,
                            "required"             => false,
                            "layoutListDisabled"   => true,
                            "layoutDetailDisabled" => true,
                            "massUpdateDisabled"   => true,
                            "filterDisabled"       => true,
                            "exportDisabled"       => true,
                            "importDisabled"       => true,
                            "emHidden"             => true
                        ];

                        if (isset($fieldDefs['multilangLocale'])) {
                            $data['entityDefs'][$entityType]['fields'][$v . 'AllUnits']['multilangLocale'] = $fieldDefs['multilangLocale'];
                        }

                        $data['entityDefs'][$entityType]['fields'][$v . 'UnitData'] = [
                            "type"                 => "jsonObject",
                            "notStorable"          => true,
                            "mainField"            => $field,
                            "required"             => false,
                            "layoutListDisabled"   => true,
                            "layoutDetailDisabled" => true,
                            "massUpdateDisabled"   => true,
                            "filterDisabled"       => true,
                            "exportDisabled"       => true,
                            "importDisabled"       => true,
                            "emHidden"             => true
                        ];

                        if (isset($fieldDefs['multilangLocale'])) {
                            $data['entityDefs'][$entityType]['fields'][$v . 'UnitData']['multilangLocale'] = $fieldDefs['multilangLocale'];
                        }
                    }
                }

                if ($hasPrefix && in_array($fieldDefs['type'], ['int', 'float', 'varchar'])) {
                    $prefixFieldName = $field . 'Prefix';
                    $prefixData      = !empty($fieldDefs['data']) ? (is_string($fieldDefs['data']) ? json_decode($fieldDefs['data'], true) : $fieldDefs['data']) : [];
                    $where           = $prefixData['where'] ?? [];

                    $data['entityDefs'][$entityType]['fields'][$prefixFieldName] = [
                        "type"          => "link",
                        "prefixIdField" => true,
                        "where"         => $where,
                        "mainField"     => $field,
                        "required"      => false,
                        "readOnly"      => !empty($fieldDefs['readOnly']),
                        "protected"     => !empty($fieldDefs['protected']),
                        "notStorable"   => $notStorable,
                        "emHidden"      => true
                    ];

                    if (isset($fieldDefs['multilangLocale'])) {
                        $data['entityDefs'][$entityType]['fields'][$prefixFieldName]['multilangLocale'] = $fieldDefs['multilangLocale'];
                    }

                    $data['entityDefs'][$entityType]['links'][$prefixFieldName] = [
                        "type"                        => "belongsTo",
                        "entity"                      => "Prefix",
                        "skipOrmDefs"                 => $notStorable,
                        'layoutRelationshipsDisabled' => true,
                    ];

                    $virtualFieldName = 'combined' . ucfirst($field);
                    if (!isset($data['entityDefs'][$entityType]['fields'][$virtualFieldName])) {
                        $data['entityDefs'][$entityType]['fields'][$field]['labelField'] = $virtualFieldName;
                        $data['entityDefs'][$entityType]['fields'][$virtualFieldName]    = [
                            "type"               => "varchar",
                            "notStorable"        => true,
                            "view"               => "views/fields/combined-{$fieldDefs['type']}",
                            "measureId"          => null,
                            "prefixEnabled"      => true,
                            "where"              => $where,
                            "mainField"          => $field,
                            "combinedField"      => true,
                            "required"           => false,
                            "filterDisabled"     => $fieldDefs['type'] === 'varchar',
                            "massUpdateDisabled" => true,
                            "importDisabled"     => true,
                            "emHidden"           => true
                        ];

                        if ($visibleLogic = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['visible'] ?? null) {
                            $data['entityDefs'][$entityType]['fields'][$virtualFieldName]['conditionalProperties']['visible'] = $visibleLogic;
                        }

                        if ($readOnly = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['readOnly'] ?? null) {
                            $data['entityDefs'][$entityType]['fields'][$virtualFieldName]['conditionalProperties']['readOnly'] = $readOnly;
                        }

                        if ($requireLogic = $data['entityDefs'][$entityType]['fields'][$field]['conditionalProperties']['required'] ?? null) {
                            $data['entityDefs'][$entityType]['fields'][$virtualFieldName]['conditionalProperties']['required'] = $requireLogic;
                        }
                    }
                }
            }
        }
    }

    private function prepareScriptFields(array &$data): void
    {
        foreach ($data['entityDefs'] as $entityType => $entityDefs) {
            if (empty($entityDefs['fields'])) {
                continue 1;
            }
            foreach ($entityDefs['fields'] as $field => $fieldDefs) {
                if (!empty($fieldDefs['type']) && $fieldDefs['type'] === 'script') {
                    $data['entityDefs'][$entityType]['fields'][$field]['readOnly']           = true;
                    $data['entityDefs'][$entityType]['fields'][$field]['importDisabled']     = true;
                    $data['entityDefs'][$entityType]['fields'][$field]['massUpdateDisabled'] = true;

                    switch ($fieldDefs['outputType']) {
                        case 'int':
                            $data['entityDefs'][$entityType]['fields'][$field]['view'] = "views/fields/int";
                            break;
                        case 'float':
                            $data['entityDefs'][$entityType]['fields'][$field]['view'] = "views/fields/float";
                            break;
                        case 'bool':
                            $data['entityDefs'][$entityType]['fields'][$field]['view'] = "views/fields/bool";
                            break;
                        case 'date':
                            $data['entityDefs'][$entityType]['fields'][$field]['view'] = "views/fields/date";
                            break;
                        case 'datetime':
                            $data['entityDefs'][$entityType]['fields'][$field]['view'] = "views/fields/datetime";
                            break;
                        default:
                            $data['entityDefs'][$entityType]['fields'][$field]['view']                          = "views/fields/text";
                            $data['entityDefs'][$entityType]['fields'][$field]['useDisabledTextareaInViewMode'] = true;
                    }
                }
            }
        }
    }

    private function prepareDropdownFields(array &$data): void
    {
        foreach ($data['entityDefs'] as $entityType => $entityDefs) {
            if (empty($entityDefs['fields'])) {
                continue;
            }

            foreach ($entityDefs['fields'] as $field => $fieldDefs) {
                $dropdownTypes = ['link', 'linkMultiple', 'measure'];
                if (!empty($fieldDefs['type'])
                    && in_array(
                        $fieldDefs['type'],
                        $dropdownTypes
                    )
                    && empty($fieldDefs['view'])) {
                    if (!empty($fieldDefs['dropdown'])) {
                        $viewType                                                                 = $fieldDefs['type'] === 'linkMultiple' ? 'link-multiple' : $fieldDefs['type'];
                        $data['entityDefs'][$entityType]['fields'][$field]['view']                = "views/fields/$viewType-dropdown";
                        $data['entityDefs'][$entityType]['fields'][$field]['ignoreViewForSearch'] = true;
                    }
                }

                if (!empty($fieldDefs['type']) && $fieldDefs['type'] === 'enum' && empty($fieldDefs['optionColors']) && empty($fieldDefs['view'])) {
                    $data['entityDefs'][$entityType]['fields'][$field]['view'] = "views/fields/enum";
                }
            }
        }
    }
}
