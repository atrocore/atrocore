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
use Atro\MetadataSources\MetadataTemplates;
use Espo\Core\Utils\Database\Orm\RelationManager;

final class BuildRelationEntities implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 10000;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->prepareRelationEntities($metadata);
        $this->prepareRelationSortOrder($metadata);
    }

    private function prepareRelationEntities(array &$data): void
    {
        if (empty($data['entityDefs'])) {
            return;
        }

        $relationManager = new RelationManager($data['entityDefs']);

        $relations = [];
        foreach ($data['entityDefs'] as $entityName => $entityDefs) {
            if (empty($entityDefs['links'])) {
                continue;
            }
            foreach ($entityDefs['links'] as $linkName => $linkParams) {
                if (isset($linkParams['skipOrmDefs']) && $linkParams['skipOrmDefs'] === true) {
                    continue;
                }
                $convertedLink = $relationManager->convert($linkName, $linkParams, $entityName, []);
                if (isset($convertedLink[$entityName]['relations'])) {
                    foreach ($convertedLink[$entityName]['relations'] as $k => $v) {
                        $relations[$entityName]['relations'][$k] = $v;
                    }
                }
            }
        }

        $res = [];

        foreach ($relations as $scope => $entityDefs) {
            foreach ($entityDefs['relations'] as $relationParams) {
                if (empty($relationParams['type']) || $relationParams['type'] !== 'manyMany') {
                    continue;
                }

                $entityName = ucfirst($relationParams['relationName']);

                if (isset($res[$entityName])) {
                    continue;
                }

                $ignoredEntity = (!empty($data['scopes'][$entityName]['associatesForEntity'])) || strpos($entityName, 'Hierarchy') !== false;

                $additionalFields = [];
                if (!$ignoredEntity && !empty($data['entityDefs'][$entityName]['fields'])) {
                    $additionalFields = array_filter($data['entityDefs'][$entityName]['fields'], function ($row) {
                        return empty($row['relationField']) && empty($row['notStorable']);
                    });
                }

                if (!empty($relationParams['midKeys'])) {
                    $leftId = $relationParams['midKeys'][0];
                    $left   = substr($leftId, 0, -2);

                    $rightId = $relationParams['midKeys'][1];
                    $right   = substr($rightId, 0, -2);

                    if ($entityName === 'EntityTeam') {
                        $res[$entityName]['fields'][$leftId] = [
                            'type'     => 'varchar',
                            'len'      => 36,
                            'required' => true
                        ];
                    } else {
                        $res[$entityName]['fields'][$left] = [
                            'type'          => 'link',
                            'required'      => true,
                            'relationField' => true
                        ];
                        $res[$entityName]['links'][$left]  = [
                            'type'   => 'belongsTo',
                            'entity' => $scope
                        ];

                        if (($data['scopes'][$scope]['type'] ?? null) === 'ReferenceData') {
                            $res[$entityName]['links'][$left]['skipOrmDefs'] = true;
                        }

                        if (!empty($data['scopes'][$scope]['nameField'])) {
                            $res[$entityName]['fields'][$left]['foreignName'] = $data['scopes'][$scope]['nameField'];
                            $res[$entityName]['links'][$left]['foreignName']  = $data['scopes'][$scope]['nameField'];
                        }

                        if (!empty($additionalFields)) {
                            $relFieldName = $left . ucfirst(Util::pluralize($right));

                            $res[$entityName]['links'][$left]['foreign']         = $relFieldName;
                            $data['entityDefs'][$scope]['fields'][$relFieldName] = array_merge([
                                'type'                     => 'linkMultiple',
                                'linkToRelationEntity'     => $relationParams['entity'],
                                'layoutDetailDisabled'     => true,
                                'layoutNavigationDisabled' => true,
                                'massUpdateDisabled'       => true,
                                'noLoad'                   => true
                            ], $data['entityDefs'][$scope]['fields'][$relFieldName] ?? []);
                            $data['entityDefs'][$scope]['links'][$relFieldName]  = array_merge([
                                'type'    => 'hasMany',
                                'foreign' => $left,
                                'entity'  => $entityName
                            ], $data['entityDefs'][$scope]['links'][$relFieldName] ?? []);
                        }
                    }

                    $res[$entityName]['fields'][$right] = [
                        'type'          => 'link',
                        'required'      => empty($data['scopes'][$entityName]['associatesForEntity']),
                        'relationField' => true
                    ];
                    $res[$entityName]['links'][$right]  = [
                        'type'   => 'belongsTo',
                        'entity' => $relationParams['entity']
                    ];

                    if (($data['scopes'][$relationParams['entity']]['type'] ?? null) === 'ReferenceData') {
                        $res[$entityName]['links'][$right]['skipOrmDefs'] = true;
                    }

                    if (!empty($data['scopes'][$relationParams['entity']]['nameField'])) {
                        $res[$entityName]['fields'][$right]['foreignName'] = $data['scopes'][$relationParams['entity']]['nameField'];
                        $res[$entityName]['links'][$right]['foreignName']  = $data['scopes'][$relationParams['entity']]['nameField'];
                    }

                    if (!empty($additionalFields) && !empty($relationParams['foreign'])) {
                        $relFieldName = $right . ucfirst(Util::pluralize($left));
                        if (empty($data['entityDefs'][$relationParams['entity']]['fields'][$relFieldName])
                            && empty($data['entityDefs'][$relationParams['entity']]['links'][$relFieldName])) {
                            $res[$entityName]['links'][$right]['foreign']                           = $relFieldName;
                            $data['entityDefs'][$relationParams['entity']]['fields'][$relFieldName] = [
                                'type'                     => 'linkMultiple',
                                'linkToRelationEntity'     => $scope,
                                'layoutNavigationDisabled' => true,
                                'layoutDetailDisabled'     => true,
                                'massUpdateDisabled'       => true,
                                'noLoad'                   => true
                            ];
                            $data['entityDefs'][$relationParams['entity']]['links'][$relFieldName]  = [
                                'type'    => 'hasMany',
                                'foreign' => $right,
                                'entity'  => $entityName
                            ];
                        }
                    }

                    $res[$entityName]['uniqueIndexes']['unique_relation'] = [
                        'deleted',
                        Util::toUnderScore($leftId),
                        Util::toUnderScore($rightId)
                    ];
                }

                if (!empty($relationParams['additionalColumns'])) {
                    foreach ($relationParams['additionalColumns'] as $fieldName => $fieldParams) {
                        if (!isset($fieldParams['type'])) {
                            $fieldParams = array_merge($fieldParams, ['type' => 'varchar', 'len' => 255]);
                        }
                        $res[$entityName]['fields'][$fieldName] = $fieldParams;
                    }
                }

                if (!empty($relationParams['conditions'])) {
                    foreach ($relationParams['conditions'] as $fieldName => $fieldParams) {
                        $res[$entityName]['uniqueIndexes']['unique_relation'][] = Util::toUnderScore($fieldName);
                    }
                }
            }
        }

        $templates = $this->context->getSource(MetadataTemplates::class)['Relation'];
        $defaultClientDefs = $templates['clientDefs'];
        $defaultEntityDefs = $templates['entityDefs'];
        $defaultScopes = $templates['scopes'];

        $defaultEntityDefs['fields']['created'] = [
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

        $defaultEntityDefs['fields']['modified'] = [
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

        foreach ($res as $entityName => $entityDefs) {
            $current                         = $data['clientDefs'][$entityName] ?? [];
            $data['clientDefs'][$entityName] = empty($current)
                ? $defaultClientDefs
                : Util::merge(
                    $defaultClientDefs,
                    $current
                );

            $current = $data['entityDefs'][$entityName] ?? [];
            $current = empty($current) ? $entityDefs : Util::merge($entityDefs, $current);

            $data['entityDefs'][$entityName] = Util::merge($defaultEntityDefs, $current);

            $current                     = $data['scopes'][$entityName] ?? [];
            $data['scopes'][$entityName] = empty($current) ? $defaultScopes : Util::merge($defaultScopes, $current);

            if (!empty($data['scopes'][$entityName]['isHierarchyEntity'])) {
                $data['scopes'][$entityName]['acl'] = true;
            }
            if (!isset($data['scopes'][$entityName]['streamDisabled'])) {
                $data['scopes'][$entityName]['streamDisabled'] = true;
            }

            $data['scopes'][$entityName]['tab'] = false;
            if (!isset($data['scopes'][$entityName]['layouts'])) {
                $data['scopes'][$entityName]['layouts'] = true;
            }
            $data['scopes'][$entityName]['customizable']  = false;
            $data['scopes'][$entityName]['mergeDisabled'] = true;
        }
    }

    private function prepareRelationSortOrder(array &$data): void
    {
        foreach ($data['entityDefs'] as $entityName => $entityDefs) {
            foreach ($entityDefs['links'] ?? [] as $link => $linkDefs) {
                $fieldDefs = $entityDefs['fields'][$link] ?? [];
                if (empty($linkDefs['sortField']) || ($fieldDefs['type'] ?? null) !== 'linkMultiple' || isset($fieldDefs['orderBy'])) {
                    continue;
                }

                $data['entityDefs'][$entityName]['fields'][$link]['orderBy'] = !empty($linkDefs['relationName'])
                    ? Util::toUnderScore(lcfirst($linkDefs['relationName'])) . '_mm.' . $linkDefs['sortField']
                    : $linkDefs['sortField'];
                $data['entityDefs'][$entityName]['fields'][$link]['orderDirection'] = 'ASC';
            }
        }
    }
}
