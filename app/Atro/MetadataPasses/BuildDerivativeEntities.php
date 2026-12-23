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

final class BuildDerivativeEntities implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 1200;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->prepareDerivatives($metadata);
    }

    private function prepareDerivatives(array &$data): void
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return;
        }

        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (empty($scopeDefs['primaryEntityId'])) {
                continue;
            }

            $primaryEntity  = $scopeDefs['primaryEntityId'];
            $excludedFields = [];
            $usedForeigns   = [];

            foreach ($data['entityDefs'][$primaryEntity]['fields'] ?? [] as $fieldName => $fieldDefs) {
                if (empty($fieldDefs['type'])) {
                    continue;
                }

                if (!empty($fieldDefs['excludeFromDerivatives'])) {
                    $excludedFields[] = $fieldName;
                    if (empty($data['entityDefs'][$scope]['fields'][$fieldName]['type'])) {
                        unset($data['entityDefs'][$scope]['fields'][$fieldName], $data['entityDefs'][$scope]['links'][$fieldName]);
                    }
                    continue;
                }

                if (!empty($fieldDefs['required'])) {
                    $fieldDefs['required'] = false;
                }

                if (!empty($fieldDefs['notNull']) && $fieldDefs['type'] !== 'bool') {
                    $fieldDefs['notNull'] = false;
                }

                if (!empty($fieldDefs['conditionalProperties']['required'])) {
                    unset($fieldDefs['conditionalProperties']['required']);
                }

                if (!empty($fieldDefs['unique'])) {
                    $fieldDefs['unique'] = false;
                }

                $mergedFieldDefs = array_merge($fieldDefs, $data['entityDefs'][$scope]['fields'][$fieldName] ?? []);
                if (!empty($data['entityDefs'][$scope]['fields'][$fieldName]['conditionalProperties'])) {
                    $mergedFieldDefs['conditionalProperties'] = array_merge($fieldDefs['conditionalProperties'] ?? [], $data['entityDefs'][$scope]['fields'][$fieldName]['conditionalProperties']);
                }
                $fieldDefs = $mergedFieldDefs;

                if ($fieldDefs['type'] === 'link') {
                    $linkDefs = $data['entityDefs'][$primaryEntity]['links'][$fieldName] ?? null;

                    if (!empty($linkDefs)) {
                        if (($linkDefs['entity'] ?? '') !== $primaryEntity) {
                            if (!empty($linkDefs['foreign'])) {
                                $foreign = $this->getDerivativeForeignName($usedForeigns, $scope, $linkDefs['entity'], $fieldName);

                                if (!empty($data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']])) {
                                    $data['entityDefs'][$linkDefs['entity']]['fields'][$foreign] = $data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']];
                                }
                                if (!empty($data['entityDefs'][$linkDefs['entity']]['links'][$linkDefs['foreign']])) {
                                    $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]                       = $data['entityDefs'][$linkDefs['entity']]['links'][$linkDefs['foreign']];
                                    $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]['entity']             = $scope;
                                    $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]['derivativePrepared'] = true;
                                }

                                $linkDefs['foreign'] = $foreign;
                            }
                        } else {
                            $linkDefs['entity'] = $scope;
                        }

                        $data['entityDefs'][$scope]['links'][$fieldName] = $linkDefs;
                    }
                }

                if ($fieldDefs['type'] === 'linkMultiple') {
                    $linkDefs = $data['entityDefs'][$primaryEntity]['links'][$fieldName] ?? null;
                    if (!empty($linkDefs['derivativePrepared'])) {
                        continue;
                    }

                    if (empty($linkDefs['relationName'])) {
                        if (($linkDefs['entity'] ?? null) === $primaryEntity) {
                            $linkDefs['entity'] = $scope;
                        } else {
                            $foreign = lcfirst($scope) . 'Derivative';

                            $data['entityDefs'][$linkDefs['entity']]['fields'][$foreign] = $data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']];
                            if (!empty($data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']]['required'])) {
                                unset($data['entityDefs'][$linkDefs['entity']]['fields'][$foreign]['required']);
                                unset($data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']]['required']);

                                $data['entityDefs'][$linkDefs['entity']]['fields'][$foreign]['conditionalProperties']['required']['conditionGroup']             = [
                                    [
                                        'type'      => 'isEmpty',
                                        'attribute' => $linkDefs['foreign'] . 'Id'
                                    ]
                                ];
                                $data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']]['conditionalProperties']['required']['conditionGroup'] = [
                                    [
                                        'type'      => 'isEmpty',
                                        'attribute' => $foreign . 'Id'
                                    ]
                                ];
                            }

                            $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]           = $data['entityDefs'][$linkDefs['entity']]['links'][$linkDefs['foreign']];
                            $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]['entity'] = $scope;
                            $linkDefs['foreign']                                                  = $foreign;
                        }
                    }

                    if (!empty($linkDefs['relationName'])) {
                        if ($linkDefs['relationName'] === "{$linkDefs['entity']}Hierarchy") {
                            $relationName       = "{$scope}Hierarchy";
                            $linkDefs['entity'] = $scope;
                        } else {
                            $relationName = $scope . $linkDefs['entity'];

                            $i = 2;
                            while (!empty($data['entityDefs'][$relationName])) {
                                $relationName = $relationName . $i;
                                $i++;
                            }

                            if (($linkDefs['entity'] ?? null) === $primaryEntity) {
                                $linkDefs['entity'] = $scope;
                            } else {
                                if ($fieldName === 'followers') {
                                    $relationName = $linkDefs['entity'] . 'Followed' . $scope;
                                } elseif ($fieldName === 'teams') {
                                    $relationName = $linkDefs['relationName'];
                                } elseif (str_starts_with($linkDefs['relationName'], lcfirst($primaryEntity))) {
                                    $relationName = str_replace(lcfirst($primaryEntity), lcfirst($scope), $linkDefs['relationName']);
                                }

                                $relationDefs = $data['entityDefs'][ucfirst($linkDefs['relationName'])] ?? null;
                                if (!empty($relationDefs)) {
                                    $data['entityDefs'][ucfirst($relationName)] = Util::merge($data['entityDefs'][ucfirst($relationName)] ?? [], $relationDefs);
                                }

                                $data['scopes'][ucfirst($relationName)] = array_merge($data['scopes'][ucfirst($relationName)] ?? [], [
                                    'derivativeScope'       => $scope,
                                    'derivativeForRelation' => ucfirst($linkDefs['relationName'])
                                ]);

                                if (!empty($linkDefs['foreign'])) {
                                    $foreign = $this->getDerivativeForeignName($usedForeigns, $scope, $linkDefs['entity'], $fieldName);
                                    if (isset($data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']])) {
                                        $data['entityDefs'][$linkDefs['entity']]['fields'][$foreign] = $data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']];
                                    }
                                    $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]                       = $data['entityDefs'][$linkDefs['entity']]['links'][$linkDefs['foreign']];
                                    $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]['entity']             = $scope;
                                    $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]['relationName']       = $relationName;
                                    $data['entityDefs'][$linkDefs['entity']]['links'][$foreign]['derivativePrepared'] = true;

                                    $linkDefs['foreign'] = $foreign;
                                }
                            }

                            $data['scopes'][ucfirst($relationName)]['openApiHidden'] = true;
                        }

                        $linkDefs['relationName'] = $relationName;
                    }

                    $linkDefs['derivativePrepared'] = true;

                    $data['entityDefs'][$scope]['links'][$fieldName] = $linkDefs;
                }

                $fieldDefs['customizable'] = false;

                $data['entityDefs'][$scope]['fields'][$fieldName] = $fieldDefs;
            }

            if (!empty($data['entityDefs'][$primaryEntity]['indexes'])) {
                $data['entityDefs'][$scope]['indexes'] = $this->getDerivativeIndexes($data['entityDefs'][$primaryEntity]['indexes'], $excludedFields);
            }
            if (!empty($data['entityDefs'][$primaryEntity]['collection'])) {
                $data['entityDefs'][$scope]['collection'] = $this->getDerivativeCollection($data['entityDefs'][$primaryEntity]['collection'], $excludedFields);
            }

            $derivativeOverride = [
                'primaryEntityId' => $primaryEntity,
                'isCustom'        => true,
                'customizable'    => true,
                'layouts'         => true,
                'createdAt'       => $scopeDefs['createdAt'] ?? null,
                'modifiedAt'      => $scopeDefs['modifiedAt'] ?? null,
                'createdById'     => $scopeDefs['createdById'] ?? null,
                'modifiedById'    => $scopeDefs['modifiedById'] ?? null,
            ];
            foreach ($data['app']['derivativeEntityFields'] ?? [] as $field) {
                $derivativeOverride[$field] = $scopeDefs[$field] ?? null;
            }
            $data['scopes'][$scope] = array_merge($data['scopes'][$primaryEntity], $derivativeOverride);

            if (array_key_exists('module', $data['scopes'][$scope])) {
                unset($data['scopes'][$scope]['module']);
            }

            if (array_key_exists('isDataPipelineSource', $scopeDefs)) {
                $data['scopes'][$scope]['isDataPipelineSource'] = $scopeDefs['isDataPipelineSource'];
            } else {
                unset($data['scopes'][$scope]['isDataPipelineSource']);
            }

            if (array_key_exists('isDataPipelineTarget', $scopeDefs)) {
                $data['scopes'][$scope]['isDataPipelineTarget'] = $scopeDefs['isDataPipelineTarget'];
            } else {
                unset($data['scopes'][$scope]['isDataPipelineTarget']);
            }

            if (array_key_exists('dataPipelineTargets', $scopeDefs)) {
                $data['scopes'][$scope]['dataPipelineTargets'] = $scopeDefs['dataPipelineTargets'];
            } else {
                unset($data['scopes'][$scope]['dataPipelineTargets']);
            }

            $data['clientDefs'][$scope] = array_merge($data['clientDefs'][$primaryEntity], [
                'iconClass' => $data['clientDefs'][$scope]['iconClass'] ?? null,
            ]);

            $massActionList = array_values(array_diff(
                $data['clientDefs'][$scope]['massActionList'] ?? [],
                ['dataPipelineTransformSource', 'dataPipelineUpdateFromSource']
            ));

            if (!empty($scopeDefs['dataPipelineTargets'])) {
                $massActionList[] = 'dataPipelineTransformSource';
            }

            if (!empty($scopeDefs['isDataPipelineTarget'])) {
                $massActionList[] = 'dataPipelineUpdateFromSource';
            }

            if (!empty($massActionList)) {
                $data['clientDefs'][$scope]['massActionList'] = $massActionList;
            } else {
                unset($data['clientDefs'][$scope]['massActionList']);
            }

            $data['clientDefs'][$scope]['detailActions']['updateMasterRecord'] = [
                "url"       => "$scope/{{id}}/updateMasterRecord",
                "sortOrder" => 250
            ];
            $data['clientDefs'][$scope]['listActions']['updateMasterRecord']   = [
                "url"       => "$scope/{{id}}/updateMasterRecord",
                "sortOrder" => 250
            ];

            $linkName = 'derived' . ucfirst($scope) . 'Records';

            $data['entityDefs'][$scope]['fields']['masterRecord'] = [
                'type'        => 'link',
                'required'    => false,
                'dataLineage' => true
            ];
            $data['entityDefs'][$scope]['links']['masterRecord']  = [
                'type'    => 'belongsTo',
                'foreign' => $linkName,
                'entity'  => $primaryEntity
            ];

            $data['entityDefs'][$primaryEntity]['fields'][$linkName] = [
                'type'   => 'linkMultiple',
                'noLoad' => true
            ];
            $data['entityDefs'][$primaryEntity]['links'][$linkName]  = [
                'type'         => 'hasMany',
                'foreign'      => 'masterRecord',
                'entity'       => $scope,
                'notMergeable' => true
            ];
        }
    }

    private function getDerivativeForeignName(array &$usedForeigns, string $scope, string $targetEntity, string $fieldName): string
    {
        $foreign = lcfirst($scope) . 'sDerivatives';

        if (isset($usedForeigns[$targetEntity][$foreign]) && $usedForeigns[$targetEntity][$foreign] !== $fieldName) {
            $foreign .= ucfirst($fieldName);
        }

        $usedForeigns[$targetEntity][$foreign] = $fieldName;

        return $foreign;
    }

    private function getDerivativeIndexes(array $indexes, array $excludedFields): array
    {
        $excludedColumns = [];
        foreach ($excludedFields as $field) {
            array_push($excludedColumns, $field, $field . 'Id', $field . 'Type');
        }

        foreach ($indexes as $indexName => $indexDefs) {
            if (!empty(array_intersect($indexDefs['columns'] ?? [], $excludedColumns))) {
                unset($indexes[$indexName]);
            }
        }

        return $indexes;
    }

    private function getDerivativeCollection(array $collection, array $excludedFields): array
    {
        if (in_array($collection['sortBy'] ?? null, $excludedFields, true)) {
            unset($collection['sortBy'], $collection['asc']);
        }

        if (!empty($collection['textFilterFields'])) {
            $collection['textFilterFields'] = array_values(array_diff($collection['textFilterFields'], $excludedFields));
        }

        return $collection;
    }
}
