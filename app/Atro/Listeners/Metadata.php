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

namespace Atro\Listeners;

use Atro\Core\ActionTypes\AbstractAction;
use Atro\Core\ActionTypes\AbstractBulkAction;
use Atro\ConditionTypes\AbstractConditionType;
use Atro\Console\CreateAction;
use Atro\Console\CreateConditionType;
use Atro\Core\EventManager\Event;
use Atro\Core\LinkResolution\Definition;
use Atro\Core\LinkResolution\Exceptions\InvalidDefinition;
use Atro\Core\Templates\Repositories\ReferenceData;
use Atro\Entities\File;
use Atro\Repositories\NotificationRule;
use Atro\Repositories\PreviewTemplate;
use Doctrine\DBAL\ParameterType;
use Espo\Core\Utils\Database\Orm\RelationManager;
use Atro\Core\Utils\Metadata as MetadataUtil;
use Atro\Core\Utils\Util;
use Atro\Repositories\Matching as MatchingRepository;

class Metadata extends AbstractMetadataListener
{
    public function loadData(Event $event): void
    {
        $data = $event->getArgument('data');

        $this->prepareSubtypeScopes($data);
        $this->addFollowersField($data);
        $this->prepareUserProfile($data);

        $this->prepareDataPipeline($data);

        $event->setArgument('data', $data);
    }

    public function modify(Event $event): void
    {
        $data = $event->getArgument('data');

        $data['scopes']['Folder']['multiParents'] = false;

        $this->prepareHierarchyLinks($data);

        $data = $this->addOwner($data);

        $this->addBoolFilters($data);

        $data = $this->addArchive($data);

        $data = $this->addActive($data);

        $this->addTree($data);

        $this->prepareActionSet($data);

        $this->prepareSubtypes($data);

        $this->prepareDerivatives($data);

        $this->prepareLinkResolutions($data);

        $this->prepareKeyGroupingConsolidations($data);

        $this->addAttributesToEntity($data);

        $data = $this->prepareMultiLang($data);

        $data = $this->setForeignName($data);

        $data = $this->prepareHierarchyEntities($data);

        $this->prepareRanges($data);

        $this->prepareUnitsAndPrefixes($data);

        $this->setTranslationRequiredLanguage($data);

        $this->prepareScriptField($data);

        $this->prepareDropdownField($data);

        $this->prepareAclActionLevelListMap($data);

        $this->addPreviewTemplates($data);

        $this->prepareNotificationRuleTransportField($data);

        $this->addNotificationRulesToCache($data);

        $data['multilang']['languageList'] = $data['entityDefs']['Language']['fields']['code']['options'];

        $data['entityDefs']['Translation']['fields']['customizedLanguages']['options'] = $this->getLocaleLanguageCodes();

        $this->preparePersonalDataTables($data);

        $this->putCustomCodeActions($data);

        $this->putCustomCodeConditionTypes($data);

        $this->addAssociateToEntity($data);

        $this->addActiveLanguagesToEntity($data);

        $data = $this->prepareClassificationAttributeMetadata($data);

        $this->addClassificationToEntity($data);

        $this->pushDynamicActions($data);

        $this->prepareMetadataViaMatchings($data);

        $this->addThumbnailFieldsByTypesToFile($data);

        $this->prepareEntityFieldScriptLocales($data);

        $this->prepareTextFilterFields($data);

        $event->setArgument('data', $data);
    }

    public function afterInit(Event $event): void
    {
        $data = $event->getArgument('data');

        $this->prepareRelationEntities($data);

        $this->prepareRelationSortOrder($data);

        $this->prepareEntityMethods($data);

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

        $event->setArgument('data', $data);
    }

    protected function prepareEntityMethods(array &$data): void
    {
        foreach ($data['app']['entityMethods'] ?? [] as $name => $method) {
            if (method_exists(\Espo\ORM\Entity::class, $name)) {
                $GLOBALS['log']->error("Entity method '$name' is not registered: the entity class already has a method of this name.");
                unset($data['app']['entityMethods'][$name]);
            }
        }
    }

    protected function putCustomCodeActions(array &$data): void
    {
        $handlers = [];
        $bulkHandlers = [];

        $dir = CreateAction::DIR;
        foreach (is_dir($dir) ? scandir($dir) : [] as $fileName) {
            if (!preg_match('/\.php$/i', $fileName)) {
                continue;
            }

            $name = str_replace('.php', '', $fileName);
            $className = '\\CustomActions\\' . $name;

            if (!class_exists($className) || !is_a($className, AbstractAction::class, true)) {
                continue;
            }

            $isBulk = is_a($className, AbstractBulkAction::class, true);
            if ($isBulk) {
                $bulkHandlers[] = $name;
            }

            $handlers[] = $name;
            $data['app']['actionCustomHandlers'][$name] = [
                'className'   => $className,
                'bulk'        => $isBulk,
                'typeLabel'   => $className::getTypeLabel(),
                'name'        => $className::getName(),
                'description' => $className::getDescription(),
            ];
        }

        $fields = &$data['entityDefs']['ActionTypeCustom']['fields'];
        $fields['handler']['options'] = $handlers;
        foreach (['searchEntity', 'applyToPreselectedRecords'] as $field) {
            $fields[$field]['conditionalProperties']['visible']['conditionGroup'][] = [
                'type'      => 'in',
                'attribute' => 'handler',
                'value'     => $bulkHandlers,
            ];
        }
    }

    protected function putCustomCodeConditionTypes(array &$data): void
    {
        foreach (Util::scanDir(CreateConditionType::DIR) as $fileName) {
            $type = str_replace('.php', '', $fileName);

            $className = "\\CustomConditionTypes\\$type";
            if (is_a($className, AbstractConditionType::class, true)) {
                $data['app']['conditionsTypes'][$type] = [
                    'label'      => $className::getTypeLabel(),
                    'entityName' => $className::getEntityName(),
                    'className'  => $className,
                ];
            }
        }
    }

    protected function prepareLinkResolutions(array &$data): void
    {
        if (!$this->getConfig()->get('isInstalled', false)) {
            return;
        }

        $rows = $this->getDataManager()->getCacheData('link_resolution');
        if ($rows === null) {
            try {
                $rows = $this->getDbal()->createQueryBuilder()
                    ->select('id, contributor_entity_id, original_link_entity_id, source_link_field, resolved_link_field')
                    ->from('link_resolution')
                    ->where('deleted = :false')
                    ->andWhere('contributor_entity_id IS NOT NULL')
                    ->andWhere('original_link_entity_id IS NOT NULL')
                    ->andWhere('resolved_link_field IS NOT NULL')
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->fetchAllAssociative();
            } catch (\Throwable $e) {
                $rows = [];
            }
        }
        $this->getDataManager()->setCacheData('link_resolution', $rows);

        $contributorEntities = [];

        foreach ($rows as $row) {
            try {
                $definition = Definition::build(
                    [
                        'contributorEntityId'  => $row['contributor_entity_id'],
                        'originalLinkEntityId' => $row['original_link_entity_id'],
                        'sourceLinkField'      => $row['source_link_field'],
                        'resolvedLinkField'    => $row['resolved_link_field'],
                    ],
                    $data['scopes'] ?? [],
                    $data['entityDefs'] ?? []
                );
            } catch (InvalidDefinition $e) {
                continue;
            }

            $id = $row['id'];

            $data['app']['linkResolutions'][$id] = $definition;

            $contributorEntities[$definition['contributorEntity']] = $definition['contributorEntity'];

            $data['scopes'][$definition['contributorEntity']]['linkResolutionContributorOf'][] = $id;
            $data['clientDefs'][$definition['contributorEntity']]['detailActions']['resolveLinks'] = [
                'url'       => 'contributorLinkResolution',
                'refresh'   => true,
                'sortOrder' => 240,
            ];
            $data['clientDefs'][$definition['contributorEntity']]['listActions']['resolveLinks']   = [
                'url'       => 'contributorLinkResolution',
                'sortOrder' => 240,
            ];
            $data['scopes'][$definition['originalLinkEntity']]['linkResolutionOriginalOf'][]   = $id;
            $data['scopes'][$definition['linkedContributorEntity']]['linkResolutionLinkedOf'][] = $id;
            $data['scopes'][$definition['masterEntity']]['linkResolutionMasterOf'][]            = $id;

            $field = $definition['originalLinkField'];
            $data['entityDefs'][$definition['contributorEntity']]['fields'][$field] = [
                'type'               => 'link',
                'labelKey'           => "Global.scopeNames.{$definition['originalLinkTargetEntity']}",
                'readOnly'           => true,
                'importDisabled'     => true,
                'massUpdateDisabled' => true,
                'dataLineage'        => true,
                'duplicateIgnore'    => true,
                'customizable'       => false,
            ];
            $data['entityDefs'][$definition['contributorEntity']]['links'][$field]  = [
                'type'   => 'belongsTo',
                'entity' => $definition['originalLinkTargetEntity'],
            ];
        }

        sort($contributorEntities);

        $data['entityDefs']['ActionTypeResolveLink']['fields']['sourceEntity']['options'] = $contributorEntities;
    }

    protected function prepareKeyGroupingConsolidations(array &$data): void
    {
        if (!$this->getConfig()->get('isInstalled', false)) {
            return;
        }

        $masterEntities = $this->getDataManager()->getCacheData('key_grouping_consolidations');
        if ($masterEntities === null) {
            try {
                $masterEntities = $this->getDbal()->createQueryBuilder()
                    ->select('entity_id')
                    ->from('consolidation')
                    ->where('deleted = :false')
                    ->andWhere('grouping = :grouping')
                    ->andWhere('entity_id IS NOT NULL')
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->setParameter('grouping', 'byKey')
                    ->fetchFirstColumn();
            } catch (\Throwable $e) {
                $masterEntities = [];
            }
            $this->getDataManager()->setCacheData('key_grouping_consolidations', $masterEntities);
        }

        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (($scopeDefs['role'] ?? null) === 'contributor' && in_array($scopeDefs['primaryEntityId'] ?? null, $masterEntities, true)) {
                $data['scopes'][$scope]['keyGroupingConsolidation'] = true;
            }
        }
    }

    protected function prepareDataPipeline(array &$data): void
    {
        if (!$this->getConfig()->get('isInstalled', false)) {
            return;
        }

        $res = $this->getDataManager()->getCacheData('data_pipeline');
        if ($res === null) {
            try {
                $res = $this->getDbal()->createQueryBuilder()
                    ->select('id, source_entity_id, target_entity_id')
                    ->from('data_pipeline')
                    ->where('deleted = :false')
                    ->andWhere('source_entity_id IS NOT NULL')
                    ->andWhere('target_entity_id IS NOT NULL')
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->fetchAllAssociative();
            } catch (\Throwable $e) {
                $res = [];
            }
        }
        $this->getDataManager()->setCacheData('data_pipeline', $res);

        foreach ($res as $item) {
            if (empty($item['target_entity_id']) || empty($item['source_entity_id'])) {
                continue;
            }

            $sourceEntity = $item['source_entity_id'];
            $targetEntity = $item['target_entity_id'];

            $foreignField = 'source' . ucfirst($sourceEntity);
            $targetField = 'target' . ucfirst($targetEntity);

            $data['scopes'][$sourceEntity]['isDataPipelineSource'] = true;
            $data['scopes'][$sourceEntity]['dataPipelineTargets'][] = $targetEntity;
            $data['scopes'][$targetEntity]['isDataPipelineTarget'] = true;

            if (!in_array('dataPipelineTransformSource', $data['clientDefs'][$sourceEntity]['massActionList'] ?? [])) {
                $data['clientDefs'][$sourceEntity]['massActionList'][] = 'dataPipelineTransformSource';
            }

            if (!in_array('dataPipelineUpdateFromSource', $data['clientDefs'][$targetEntity]['massActionList'] ?? [])) {
                $data['clientDefs'][$targetEntity]['massActionList'][] = 'dataPipelineUpdateFromSource';
            }

            $data['entityDefs'][$sourceEntity]['fields'][$targetField] = [
                'type'               => 'link',
                'labelKey'           => "Global.scopeNames.{$targetEntity}",
                'readOnly'           => true,
                'importDisabled'     => true,
                'massUpdateDisabled' => true,
                'dataLineage'        => true,
                'duplicateIgnore'    => true,
            ];

            $data['entityDefs'][$sourceEntity]['links'][$targetField] = [
                'type'         => 'belongsTo',
                'relationType' => 'oneToOne',
                'noIndex'      => true,
                'foreign'      => $foreignField,
                'entity'       => $targetEntity
            ];

            $data['entityDefs'][$targetEntity]['fields'][$foreignField] = [
                'type'               => 'link',
                'labelKey'           => "Global.scopeNames.{$sourceEntity}",
                'readOnly'           => true,
                'importDisabled'     => true,
                'massUpdateDisabled' => true,
                'dataLineage'        => true,
                'duplicateIgnore'    => true,
            ];
            $data['entityDefs'][$targetEntity]['links'][$foreignField]  = [
                'type'    => 'hasOne',
                'foreign' => $targetField,
                'entity'  => $sourceEntity
            ];
        }
    }

    protected function prepareUserProfile(array &$data): void
    {
        $data['entityDefs']['UserProfile'] = $data['entityDefs']['User'];

        $systemFields = [
            'type',
            'password',
            'passwordConfirm',
            'token',
            'ipAddress',
            'defaultTeam',
            'acceptanceStatus',
            'sendAccessInfo'
        ];

        foreach ($systemFields as $field) {
            unset($data['entityDefs']['UserProfile']['fields'][$field]);
        }
    }

    protected function prepareSubtypeScopes(array &$data): void
    {
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (empty($scopeDefs['supertypeId'])) {
                continue;
            }

            $data['scopes'][$scope] = array_merge($scopeDefs, [
                'tab'                  => false,
                'acl'                  => false,
                'notifications'        => false,
                'hasOwner'             => false,
                'hasAssignedUser'      => false,
                'hasTeam'              => false,
                'hasActive'            => false,
                'hasArchive'           => false,
                'hasAttribute'         => false,
                'hasClassification'    => false,
                'hasAssociate'         => false,
                'containsPersonalData' => false,
                'streamDisabled'       => true,
                'followDisabled'       => true,
                'disableActionHistory' => true,
                'derivativeEnabled'    => false,
            ]);
        }
    }

    protected function addFollowersField(array &$data): void
    {
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (empty($scopeDefs['type'])) {
                continue;
            }

            if (array_key_exists('stream', $scopeDefs) && !array_key_exists('streamDisabled', $scopeDefs)) {
                $data['scopes'][$scope]['streamDisabled'] = $scopeDefs['streamDisabled'] = empty($scopeDefs['stream']);
            }

            if (!empty($scopeDefs['streamDisabled']) || !empty($scopeDefs['followDisabled']) || !empty($scopeDefs['notStorable'])) {
                continue;
            }

            $relationshipEntity = 'UserFollowed' . $scope;

            $data['entityDefs'][$scope]['fields']['followers'] = [
                'type'   => 'linkMultiple',
                'noLoad' => true
            ];

            $data['entityDefs'][$scope]['links']['followers'] = [
                'type'         => 'hasMany',
                'relationName' => $relationshipEntity,
                'foreign'      => 'followed' . Util::pluralize($scope),
                'entity'       => 'User'
            ];

            $data['entityDefs']['User']['fields']['followed' . Util::pluralize($scope)] = [
                'type'   => 'linkMultiple',
                'noLoad' => true
            ];

            $data['entityDefs']['User']['links']['followed' . Util::pluralize($scope)] = [
                'type'         => 'hasMany',
                'relationName' => $relationshipEntity,
                'foreign'      => 'followers',
                'entity'       => $scope
            ];

            $data['scopes'][$relationshipEntity]['acl']               = false;
            $data['scopes'][$relationshipEntity]['streamDisabled']    = true;
            $data['scopes'][$relationshipEntity]['matchingDisabled']  = true;
            $data['scopes'][$relationshipEntity]['selectionDisabled'] = true;
            $data['scopes'][$relationshipEntity]['openApiHidden']     = true;
        }
    }

    protected function preparePersonalDataTables(array &$data): void
    {
        foreach (array_keys($data['entityDefs']) as $scope) {
            if (in_array($data['scopes'][$scope]['type'] ?? null, ['ReferenceData', 'Archive'], true) || empty($data['scopes'][$scope]['containsPersonalData'])) {
                continue;
            }

            $inEveryRecord = false;
            foreach ($data['entityDefs'][$scope]['fields'] ?? [] as $fieldDefs) {
                if (!empty($fieldDefs['personalData']) && empty($fieldDefs['notInEveryRecord'])) {
                    $inEveryRecord = true;
                    break;
                }
            }

            if (!$inEveryRecord && !in_array('containsPersonalData', $data['clientDefs'][$scope]['boolFilterList'] ?? [])) {
                $data['clientDefs'][$scope]['boolFilterList'][] = 'containsPersonalData';
            }

            if (!in_array('erased', $data['clientDefs'][$scope]['boolFilterList'] ?? [])) {
                $data['clientDefs'][$scope]['boolFilterList'][] = 'erased';
            }

            $data['entityDefs'][$scope]['fields']['erasedAt'] = [
                'type' => 'datetime',
                'readOnly' => true,
            ];

            $data['entityDefs'][$scope . 'PersonalData'] = [
                'fields'        => [
                    'field'  => [
                        'type'     => 'varchar',
                        'required' => true
                    ],
                    'record' => [
                        'type'     => 'link',
                        'required' => true
                    ]
                ],
                'links'         => [
                    'record' => [
                        'type'          => 'belongsTo',
                        'entity'        => $scope,
                        'cascadeDelete' => true
                    ]
                ],
                'uniqueIndexes' => [
                    'unique_relationship' => ['record_id', 'field']
                ]
            ];
        }
    }

    protected function prepareAclActionLevelListMap(array &$data): void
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
                    $scopeDefs['aclActionList'] ?? \Atro\Repositories\Role::ACTIONS,
                    $disabledActions
                ));
            }
        }
    }

    protected function prepareDropdownField(array &$data): void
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

    public function pushDynamicActions(array &$data): void
    {
        if (!$this->getConfig()->get('isInstalled', false)) {
            return;
        }

        $dataManager = $this->getDataManager();

        $actions = $dataManager->getCacheData('dynamic_action');
        if ($actions === null) {
            $connection = $this->getDbal();
            try {
                $actions = $connection->createQueryBuilder()
                    ->select('a.*, COALESCE(tc.target_entity, tu.target_entity, tcu.target_entity, td.target_entity) AS target_entity, te.show_email_preview, te.email_template_id, tcs.handler')
                    ->from($connection->quoteIdentifier('action'), 'a')
                    ->leftJoin('a', 'action_type_create', 'tc', 'tc.id = a.id')
                    ->leftJoin('a', 'action_type_update', 'tu', 'tu.id = a.id')
                    ->leftJoin('a', 'action_type_create_or_update', 'tcu', 'tcu.id = a.id')
                    ->leftJoin('a', 'action_type_delete', 'td', 'td.id = a.id')
                    ->leftJoin('a', 'action_type_email', 'te', 'te.id = a.id')
                    ->leftJoin('a', 'action_type_custom', 'tcs', 'tcs.id = a.id')
                    ->where('a.deleted = :false')
                    ->andWhere('a.is_active = :true')
                    ->setParameter('true', true, ParameterType::BOOLEAN)
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->fetchAllAssociative();
            } catch (\Throwable $e) {
                $actions = [];
            }

            $dataManager->setCacheData('dynamic_action', $actions);
        }

        $this->getMemoryStorage()->set('dynamic_action', $actions);

        foreach ($actions ?? [] as $action) {
            $params = [
                'id'      => $action['id'],
                'name'    => $action['name'],
                'display' => $action['display'],
                'type'    => $action['type'],
                'acl'     => [
                    'scope'  => $action['source_entity'],
                    'action' => 'read',
                ],
            ];

            if (in_array($action['type'], ['update', 'create', 'createOrUpdate'])) {
                $params['acl'] = [
                    'scope'  => $action['target_entity'],
                    'action' => 'edit',
                ];

                $filterFields = [];
                switch ($action['type']) {
                    case 'create':
                        $filterFields = ['createdCount'];
                        break;
                    case 'update':
                        $filterFields = ['updatedCount'];
                        break;
                    case 'createOrUpdate':
                        $filterFields = ['createdCount', 'updatedCount'];
                        break;
                }

                foreach ($filterFields as $field) {
                    $data['entityDefs'][$action['target_entity']]['fields']["{$field}FilterActionExecution"] = [
                        'type'                     => 'enum',
                        'notStorable'              => true,
                        'view'                     => 'views/fields/filter-action-execution',
                        'scope'                    => $action['target_entity'],
                        'layoutDetailDisabled'     => true,
                        'layoutListDisabled'       => true,
                        'layoutMassUpdateDisabled' => true,
                        'exportDisabled'           => true,
                        'importDisabled'           => true,
                        'textFilterDisabled'       => true,
                        'emHidden'                 => true,
                        'openApiDisabled'          => true
                    ];
                }
            } elseif ($action['type'] == 'delete') {
                $params['acl'] = [
                    'scope'  => $action['target_entity'],
                    'action' => 'delete',
                ];
            }

            if (!empty($action['icon_class']) && !empty($data['app']['systemIcons'][$action['icon_class']]['path'])) {
                $iconPath          = $data['app']['systemIcons'][$action['icon_class']]['path'];
                $params['iconUrl'] = $iconPath;
                $html              = '<img src="' . $iconPath . '" class="icon-button" >';
                if (empty($action['hide_text_label'])) {
                    $html .= ' ' . $action['name'];
                } else {
                    $params['tooltip'] = $action['name'];
                }
                $params['html'] = $html;
            }

            if ($action['type'] === 'custom') {
                $params['handler'] = $action['handler'] ?? null;
            }

            if ($action['type'] === 'email') {
                $params = array_merge($params, [
                    'showEmailPreview' => !empty($action['show_email_preview']),
                    'emailTemplateId'  => $action['email_template_id'] ?? '',
                ]);
            }

            if ($action['usage'] === 'entity' && !empty($action['source_entity'])) {
                $data['clientDefs'][$action['source_entity']]['dynamicEntityActions'][] = $params;
            }

            if ($action['usage'] === 'record' && !empty($action['source_entity'])) {
                $data['clientDefs'][$action['source_entity']]['dynamicRecordActions'][] = array_merge($params, [
                    'massAction' => !empty($action['mass_action']),
                ]);
            }

            if ($action['usage'] === 'field' && !empty($action['source_entity']) && !empty($action['display_field'])) {
                $data['clientDefs'][$action['source_entity']]['dynamicFieldActions'][] = array_merge($params, [
                    'displayField' => $action['display_field'],
                    'massAction'   => !empty($action['mass_action']),
                ]);
            }

            if ($action['usage'] === 'onFieldFocus') {
                $data['clientDefs'][$action['source_entity']]['dynamicOnFieldFocusActions'][] = array_merge($params, [
                    'focusField' => $action['focus_field'],
                ]);
            }

            if ($action['usage'] === 'onFieldChange') {
                $actionData   = @json_decode($action['data'], true);
                $changeFields = [];
                foreach ($actionData['field']['changeFields'] ?? [] as $item) {
                    $fieldType = $data['entityDefs'][$action['source_entity']]['fields'][$item]['type'] ?? null;
                    switch ($fieldType) {
                        case 'link':
                            $changeFields[] = $item . 'Id';
                            break;
                        case 'linkMultiple':
                            $changeFields[] = $item . 'Ids';
                            break;
                        default:
                            $changeFields[] = $item;
                    }
                }
                $data['clientDefs'][$action['source_entity']]['dynamicOnFieldChangeActions'][] = array_merge($params, [
                    'changeFields' => $changeFields,
                ]);
            }

            if ($action['usage'] === 'onRecordLoad') {
                $data['clientDefs'][$action['source_entity']]['dynamicOnRecordLoadActions'][] = $params;
            }
        }
    }

    public function setTranslationRequiredLanguage(array &$data)
    {
        $language = Util::toCamelCase(strtolower($this->getConfig()->get('mainLanguage', 'en_Us')));
        if (is_array($data['entityDefs']['Translation']['fields'][$language])) {
            $data['entityDefs']['Translation']['fields'][$language]['required'] = true;
        }
    }

    protected function prepareEntityFieldScriptLocales(array &$data): void
    {
        if (empty($locales = $this->getConfig()->get('inputLanguageList', []))) {
            return;
        }

        $fieldsDefs = &$data['entityDefs']['EntityFieldTypeScript']['fields'];
        if (empty($scriptFieldDefs = $fieldsDefs['script'] ?? null) || empty($previewFieldDefs = $fieldsDefs['preview'] ?? null)) {
            return;
        }

        foreach ($locales as $locale) {
            $field = 'script' . ucfirst(Util::toCamelCase(strtolower($locale)));
            $fieldsDefs[$field] = array_merge($scriptFieldDefs, [
                'isMultilang' => false,
                'required'    => false,
            ]);
            $fieldsDefs[$field]['conditionalProperties']['visible']['conditionGroup'][] = [
                'type'      => 'isTrue',
                'attribute' => 'isMultilang',
            ];

            $previewField = 'preview' . ucfirst(Util::toCamelCase(strtolower($locale)));
            $fieldsDefs[$previewField] = array_merge($previewFieldDefs, [
                'readOnly'    => true,
                'notStorable' => true,
                'isMultilang' => false,
                'required'    => false,
            ]);
            $fieldsDefs[$previewField]['conditionalProperties']['visible']['conditionGroup'][] = [
                'type'      => 'isTrue',
                'attribute' => 'isMultilang',
            ];
        }
    }

    protected function prepareScriptField(array &$data): void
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

    protected function prepareTextFilterFields(array &$data): void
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

    protected function prepareUnitsAndPrefixes(array &$data): void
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

    protected function prepareRanges(array &$data): void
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

    protected function prepareRelationEntities(array &$data): void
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

                // MIDDLE columns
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

                // ADDITIONAL columns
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

        $defaultClientDefs = json_decode(
            file_get_contents(dirname(__DIR__) . '/Core/Templates/Metadata/Relation/clientDefs.json'),
            true
        );
        $defaultEntityDefs = json_decode(
            file_get_contents(dirname(__DIR__) . '/Core/Templates/Metadata/Relation/entityDefs.json'),
            true
        );
        $defaultScopes     = json_decode(
            file_get_contents(dirname(__DIR__) . '/Core/Templates/Metadata/Relation/scopes.json'),
            true
        );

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

    protected function prepareRelationSortOrder(array &$data): void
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

    protected function prepareHierarchyLinks(array &$data): void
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

    protected function prepareHierarchyEntities(array $data): array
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
                $this->getConfig()->get('isInstalled')
                && $this->getConfig()->get('database')['driver'] === 'pdo_pgsql'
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

        return $data;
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

    protected function setForeignName(array $data): array
    {
        foreach ($data['entityDefs'] as $scope => $scopeData) {
            if (empty($scopeData['fields'])) {
                continue;
            }

            foreach ($scopeData['fields'] as $fieldName => $fieldData) {
                if (!empty($fieldData['foreignName'])) {
                    $data['entityDefs'][$scope]['links'][$fieldName]['foreignName'] = $fieldData['foreignName'];
                }
            }

            foreach ($scopeData['links'] ?? [] as $linkName => $linkData) {
                if (empty($data['entityDefs'][$scope]['links'][$linkName]['foreignName']) && !empty($linkData['entity'])) {
                    $nameField = $data['scopes'][$linkData['entity']]['nameField'] ?? null;
                    if (!empty($nameField) && !empty($data['entityDefs'][$linkData['entity']]['fields'][$nameField])) {
                        $data['entityDefs'][$scope]['links'][$linkName]['foreignName'] = $nameField;
                    }
                }
            }
        }

        return $data;
    }

    /**
     * @param array $data
     *
     * @return array
     */
    protected function prepareMultiLang(array $data): array
    {
        // is multi-lang activated
        if (empty($this->getConfig()->get('isMultilangActive'))) {
            return $data;
        }

        // get locales
        if (empty($locales = $this->getConfig()->get('inputLanguageList', []))) {
            return $data;
        }

        /**
         * Set multi-lang fields to entity defs
         */
        foreach ($data['entityDefs'] as $scope => $rows) {
            if (!isset($rows['fields']) || !is_array($rows['fields'])) {
                continue 1;
            }
            $toSkip    = [];
            $newFields = [];
            foreach ($rows['fields'] as $field => $params) {
                if (in_array($field, $toSkip)) {
                    continue 1;
                }

                $newFields[$field] = $params;

                if (empty($params['type'])) {
                    continue;
                }

                $multilingual = !empty($data['fields'][$params['type']]['multilingual']);

                if ($multilingual && !empty($params['isMultilang'])) {
                    $newFields[$field]['lingualFields'] = [];
                    foreach ($locales as $locale) {
                        // prepare locale
                        $preparedLocale = ucfirst(Util::toCamelCase(strtolower($locale)));

                        // prepare multi-lang field
                        $mField = $field . $preparedLocale;

                        $newFields[$field]['lingualFields'][$mField] = $mField;

                        // prepare params
                        $mParams                    = $params;
                        $mParams['isMultilang']     = false;
                        $mParams['hideParams']      = ['isMultilang'];
                        $mParams['multilangField']  = $field;
                        $mParams['multilangLocale'] = $locale;
                        $mParams['isCustom']        = false;
                        $mParams['required']        = false;
                        $mParams['unique']          = false;

                        if (!empty($mParams['conditionalProperties']['required'])) {
                            unset($mParams['conditionalProperties']['required']);
                        }

                        if (in_array($mParams['type'], ['enum', 'multiEnum'])) {
                            $mParams['notStorable']     = true;
                            $mParams['optionsOriginal'] = $params['options'];
                            if (!empty($mParams['options' . $preparedLocale])) {
                                $mParams['options'] = $mParams['options' . $preparedLocale];
                            }
                            $mParams['emHidden'] = true;
                        }
                        if ($mParams['type'] == 'script' && isset($mParams['script' . $preparedLocale])) {
                            $mParams['script'] = $mParams['script' . $preparedLocale];
                        }

                        if (isset($data['entityDefs'][$scope]['fields'][$mField])) {
                            $mParams  = array_merge($mParams, $data['entityDefs'][$scope]['fields'][$mField]);
                            $toSkip[] = $mField;
                        }

                        foreach (['default', 'defaultValueType'] as $key) {
                            if (array_key_exists($key, $mParams)) {
                                unset($mParams[$key]);
                            }
                        }

                        $newFields[$mField] = $mParams;
                    }
                    $newFields[$field]['lingualFields'] = array_values($newFields[$field]['lingualFields']);
                }
            }
            $data['entityDefs'][$scope]['fields'] = $newFields;
        }

        return $data;
    }

    protected function addAttributesToEntity(array &$metadata): void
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
                            "type"      => "varchar",
                            "maxLength" => 50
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

    public function addArchive(array $data)
    {
        foreach ($data['scopes'] as $scope => $row) {
            if (!empty($row['hasArchive'])) {
                $data['entityDefs'][$scope]['fields']['isArchived']['type']    = 'bool';
                $data['entityDefs'][$scope]['fields']['isArchived']['notNull'] = true;
                $data['clientDefs'][$scope]['boolFilterList'][]                = 'onlyArchived';
                $data['clientDefs'][$scope]['boolFilterList'][]                = 'withArchived';
            }
        }

        return $data;
    }

    public function addActive(array $data)
    {
        foreach ($data['scopes'] as $scope => $row) {
            if (!empty($row['hasActive']) && empty($row['isActiveUnavailable'])) {
                $data['entityDefs'][$scope]['fields']['isActive']['type'] = 'bool';
                $data['clientDefs'][$scope]['boolFilterList'][]           = 'onlyActive';
                $data['clientDefs'][$scope]['boolFilterList'][]           = 'notActive';
            }
        }

        return $data;
    }

    protected function addTree(array &$data): void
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

    /**
     * Add owner, assigned user, team if it needs
     *
     * @param array $data
     *
     * @return array
     */
    protected function addOwner(array $data): array
    {
        foreach ($data['scopes'] as $scope => $row) {

            if (!empty($row['stream'])) {
                $data['clientDefs'][$scope]['boolFilterList'][] = 'onlyFollowed';
            }

            // for owner user
            if (!empty($row['hasOwner'])) {
                if (!isset($data['entityDefs'][$scope]['fields']['ownerUser']['type'])) {
                    $data['entityDefs'][$scope]['fields']['ownerUser']['type'] = 'link';
                }

                if (!isset($data['entityDefs'][$scope]['fields']['ownerUser']['view'])) {
                    $data['entityDefs'][$scope]['fields']['ownerUser']['view'] = 'views/fields/owner-user';
                }

                if (!isset($data['entityDefs'][$scope]['links']['ownerUser']['type'])) {
                    $data['entityDefs'][$scope]['links']['ownerUser']['type'] = 'belongsTo';
                }

                if (!isset($data['entityDefs'][$scope]['links']['ownerUser']['entity'])) {
                    $data['entityDefs'][$scope]['links']['ownerUser']['entity'] = 'User';
                }
            }

            // for assigned user
            if (!empty($row['hasAssignedUser'])) {
                if (!isset($data['entityDefs'][$scope]['fields']['assignedUser']['type'])) {
                    $data['entityDefs'][$scope]['fields']['assignedUser']['type'] = 'link';
                }

                if (!isset($data['entityDefs'][$scope]['fields']['assignedUser']['view'])) {
                    $data['entityDefs'][$scope]['fields']['assignedUser']['view'] = 'views/fields/owner-user';
                }

                if (!isset($data['entityDefs'][$scope]['links']['assignedUser']['type'])) {
                    $data['entityDefs'][$scope]['links']['assignedUser']['type'] = 'belongsTo';
                }

                if (!isset($data['entityDefs'][$scope]['links']['assignedUser']['entity'])) {
                    $data['entityDefs'][$scope]['links']['assignedUser']['entity'] = 'User';
                }
            }

            // for teams
            if (!empty($row['hasTeam'])) {
                if (!isset($data['entityDefs'][$scope]['fields']['teams']['type'])) {
                    $data['entityDefs'][$scope]['fields']['teams']['type'] = 'linkMultiple';
                }

                if (!isset($data['entityDefs'][$scope]['fields']['teams']['view'])) {
                    $data['entityDefs'][$scope]['fields']['teams']['view'] = 'views/fields/teams';
                }

                if (!isset($data['entityDefs'][$scope]['links']['teams']['type'])) {
                    $data['entityDefs'][$scope]['links']['teams']['type'] = 'hasMany';
                }

                if (!isset($data['entityDefs'][$scope]['links']['teams']['entity'])) {
                    $data['entityDefs'][$scope]['links']['teams']['entity'] = 'Team';
                }

                if (!isset($data['entityDefs'][$scope]['links']['teams']['relationName'])) {
                    $data['entityDefs'][$scope]['links']['teams']['relationName'] = 'EntityTeam';
                }

                if (!isset($data['entityDefs'][$scope]['links']['teams']['layoutRelationshipsDisabled'])) {
                    $data['entityDefs'][$scope]['links']['teams']['layoutRelationshipsDisabled'] = true;
                }
            }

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

        return $data;
    }

    /**
     * Remove field from index
     *
     * @param array  $indexes
     * @param string $fieldName
     *
     * @return array
     */
    protected function removeFieldFromIndex(array $indexes, string $fieldName): array
    {
        foreach ($indexes as $indexName => $fields) {
            // search field in index
            $key = array_search($fieldName, $fields['columns']);
            // remove field if exists
            if ($key !== false) {
                unset($indexes[$indexName]['columns'][$key]);
            }
        }

        return $indexes;
    }

    protected function addPreviewTemplates(array &$data): void
    {
        if (!$this->getConfig()->get('isInstalled', false)) {
            return;
        }

        $dataManager      = $this->getDataManager();
        $previewTemplates = $dataManager->getCacheData(PreviewTemplate::CACHE_NAME);
        if ($previewTemplates === null) {
            try {
                $previewTemplates = $this->getDbal()->createQueryBuilder()
                    ->select('id, name, entity_type, data')
                    ->from('preview_template')
                    ->where('is_active = :true')
                    ->andWhere('deleted = :false')
                    ->setParameter('true', true, ParameterType::BOOLEAN)
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->fetchAllAssociative();
            } catch (\Throwable $e) {
                $previewTemplates = [];
            }

            $dataManager->setCacheData(PreviewTemplate::CACHE_NAME, $previewTemplates);
        }

        foreach ($previewTemplates as $previewTemplate) {
            $data['clientDefs'][$previewTemplate['entity_type']]['dynamicRecordActions'][] = [
                'id'             => $previewTemplate['id'],
                'name'           => $previewTemplate['name'],
                'type'           => 'previewTemplate',
                'display'        => 'single',
                'actionViewPath' => 'views/preview-template/record/actions/preview',
                'action'         => 'showHtmlPreview',
                'optionsToPass'  => [
                    'model'
                ],
                'acl'            => [
                    'scope'  => $previewTemplate['entity_type'],
                    'action' => 'read',
                ],
                'data'           => @json_decode($previewTemplate['data'] ?? '')
            ];
        }
    }

    protected function prepareNotificationRuleTransportField(array &$data): void
    {
        foreach (array_keys($data['app']['notificationTransports'] ?? []) as $transport) {
            $data['entityDefs']['NotificationRule']['fields'][$transport . 'Active'] = [
                "type"         => "bool",
                "virtualField" => true,
                "notStorable"  => true
            ];
            // field for the notification template selected for this transport
            $data['entityDefs']['NotificationRule']['fields'][$transport . 'TemplateId']   = [
                "type"                  => "varchar",
                "virtualField"          => true,
                "notStorable"           => true,
                "filterDisabled"        => true,
                "view"                  => "views/notification-rule/fields/notification-template",
                "name"                  => $transport . 'Template',
                "t_type"                => $transport,
                "conditionalProperties" => [
                    "required" => [
                        "conditionGroup" => [
                            [
                                "type"      => "isTrue",
                                "attribute" => $transport . 'Active',
                            ],
                        ],
                    ],
                ],
            ];
            $data['entityDefs']['NotificationRule']['fields'][$transport . 'TemplateName'] = [
                "type"           => "varchar",
                "filterDisabled" => true,
                "readOnly"       => true,
                "notStorable"    => true
            ];
        }
    }

    protected function addNotificationRulesToCache(array &$data): void
    {
        if (!$this->getConfig()->get('isInstalled', false)) {
            return;
        }

        $dataManager = $this->getDataManager();
        $cachedData  = $dataManager->getCacheData(NotificationRule::CACHE_NAME);
        if (!isset($cachedData['notificationRules']) || !isset($cachedData['users']) || !isset($cachedData['notificationProfilesIds'])) {
            $notificationProfilesIds = [];
            $connection              = $this->getConnection();
            try {
                $notificationRules = $connection->createQueryBuilder()
                    ->select('nr.*')
                    ->from($connection->quoteIdentifier('notification_rule'), 'nr')
                    ->leftJoin(
                        'nr', 'notification_profile', 'np',
                        'nr.notification_profile_id = np.id AND np.deleted = :false'
                    )
                    ->where('nr.is_active = :true')
                    ->andWhere('nr.deleted = :false')
                    ->andWhere('np.is_active = :true')
                    ->setParameter('true', true, ParameterType::BOOLEAN)
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->fetchAllAssociative();
            } catch (\Throwable $e) {
                $notificationRules = [];
            }

            $users = [];

            foreach ($notificationRules as $notificationRule) {
                $notificationProfileId = $notificationRule['notification_profile_id'];

                if (!isset($users[$notificationProfileId])) {
                    try {
                        $users[$notificationProfileId] = NotificationRule::getNotificationProfileUsers(
                            $notificationProfileId,
                            $this->getConfig(), $this->getConnection()
                        );

                        if (!empty($users[$notificationProfileId])) {
                            $notificationProfilesIds[] = $notificationProfileId;
                        }
                    } catch (\Throwable $e) {
                        $users[$notificationProfileId] = [];
                    }
                }
            }

            $dataManager->setCacheData(
                NotificationRule::CACHE_NAME, $cachedData = [
                "notificationProfilesIds" => $notificationProfilesIds,
                "notificationRules"       => $notificationRules,
                "users"                   => $users
            ]
            );
        }

        $data['app']['activeNotificationProfilesIds'] = $cachedData['notificationProfilesIds'];

        foreach ($cachedData['notificationRules'] as $notificationRule) {
            if (!empty($notificationRule['entity'])) {
                $data['scopes'][$notificationRule['entity']]['notificationRuleIdByOccurrence'][$notificationRule['occurrence']][] = $notificationRule['id'];
            } else {
                $data['app']['globalNotificationRuleIdByOccurrence'][$notificationRule['occurrence']][] = $notificationRule['id'];
            }
        }
    }

    protected function addBoolFilters(array &$data): void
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

    protected function addActiveLanguagesToEntity(array &$data): void
    {
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (empty($scopeDefs['hasActiveLanguages'])) {
                continue;
            }

            $data['entityDefs'][$scope]['fields']['activeLanguages'] = [
                'type'                      => 'array',
                'notStorable'               => true,
                'readOnly'                  => true,
                'layoutDetailDisabled'      => true,
                'layoutListDisabled'        => true,
                'layoutListSmallDisabled'   => true,
                'layoutDetailSmallDisabled' => true,
                'massUpdateDisabled'        => true,
                'importDisabled'            => true,
                'exportDisabled'            => true,
            ];
        }
    }

    protected function addAssociateToEntity(array &$data): void
    {
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (!empty($scopeDefs['hasAssociate'])) {
                // relation table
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

    protected function prepareClassificationAttributeMetadata(array $data): array
    {
        // is multi-lang activated
        if (empty($this->getConfig()->get('isMultilangActive'))) {
            return $data;
        }

        // get locales
        if (empty($locales = $this->getConfig()->get('inputLanguageList', []))) {
            return $data;
        }

        foreach ($locales as $locale) {
            $camelCaseLocale                                                                          = ucfirst(Util::toCamelCase(strtolower($locale)));
            $data['entityDefs']['ClassificationAttribute']['fields']["attributeName$camelCaseLocale"] = [
                "type"                      => "varchar",
                "notStorable"               => true,
                "default"                   => null,
                "layoutListDisabled"        => true,
                "layoutListSmallDisabled"   => true,
                "layoutDetailDisabled"      => true,
                "layoutDetailSmallDisabled" => true,
                "massUpdateDisabled"        => true,
                "filterDisabled"            => true,
                "importDisabled"            => true,
                "emHidden"                  => true
            ];
        }

        return $data;
    }

    protected function addClassificationToEntity(array &$data): void
    {
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (!empty($scopeDefs['hasAttribute']) && !empty($scopeDefs['hasClassification'])) {
                $relFieldName = Util::pluralize(lcfirst($scope));

                if (empty($data['entityDefs'][$scope]['fields']['classifications'])) {
                    $data['entityDefs'][$scope]['fields']['classifications'] = [];
                }
                $data['entityDefs'][$scope]['fields']['classifications']['type']         = "linkMultiple";
                $data['entityDefs'][$scope]['fields']['classifications']['view']         = "views/fields/classifications";
                $data['entityDefs'][$scope]['fields']['classifications']['customizable'] = false;

                $data['entityDefs'][$scope]['links']['classifications'] = [
                    "type"         => "hasMany",
                    "foreign"      => $relFieldName,
                    "relationName" => "{$scope}Classification",
                    "entity"       => "Classification"
                ];

                if (!empty($scopeDefs['singleClassification'])) {
                    $data['entityDefs'][$scope]['fields']['classifications']['view']                       = 'views/fields/classifications-single';
                    $data['entityDefs'][$scope]['fields']['classifications']['ignoreTypeForMerge']         = true;
                    $data['entityDefs'][$scope]['links']['classifications']['layoutRelationshipsDisabled'] = true;
                    $data['entityDefs'][$scope]['links']['classifications']['notMergeable']                = true;
                } else {
                    $data['clientDefs'][$scope]['boolFilterList'][] = 'multipleClassifications';
                }

                $data['entityDefs']['Classification']['fields'][$relFieldName] = [
                    "type"                => "linkMultiple",
                    "noLoad"              => true,
                    "inheritanceDisabled" => true
                ];

                if (!in_array($relFieldName, $data['scopes']['Classification']['mandatoryUnInheritedFields'] ?? [])) {
                    $data['scopes']['Classification']['mandatoryUnInheritedFields'][] = $relFieldName;
                }

                $data['entityDefs']['Classification']['links'][$relFieldName] = [
                    "type"         => "hasMany",
                    "foreign"      => 'classifications',
                    "relationName" => "{$scope}Classification",
                    "entity"       => "$scope"
                ];

                $data['scopes']["{$scope}Classification"]['classificationForEntity'] = $scope;
            }
        }
    }

    protected function prepareActionSet(array &$data): void
    {
        if (!empty($data['app']['actionTypes']['set'])) {
            return;
        }

        unset($data['scopes']['ActionTypeSet'], $data['entityDefs']['ActionTypeSet'], $data['clientDefs']['ActionTypeSet']);
    }

    protected function prepareSubtypes(array &$data): void
    {
        $subtypes = [];
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (empty($scopeDefs['supertypeId']) || !in_array($scopeDefs['type'] ?? null, ['Subtype', 'ReferenceData'], true)) {
                continue;
            }

            $supertype = $scopeDefs['supertypeId'];
            if (empty($data['scopes'][$supertype])) {
                continue;
            }

            $subtypes[$supertype][] = $scope;

            $data['clientDefs'][$scope]['controller'] = 'controllers/subtype';
            $data['clientDefs'][$scope]['model'] = 'models/subtype';
            $data['clientDefs'][$scope]['views']['detail'] ??= 'views/subtype/detail';
            $data['clientDefs'][$scope]['views']['edit'] ??= 'views/subtype/edit';
            $data['clientDefs'][$scope]['recordViews']['detail'] ??= 'views/subtype/record/detail';

            $data['entityDefs'][$scope]['links']['supertype'] = [
                'type'          => 'belongsTo',
                'entity'        => $supertype,
                'key'           => 'id',
                'cascadeDelete' => true,
            ];

            if (($scopeDefs['type'] ?? null) === 'ReferenceData') {
                $data['app']['services'][$scope] ??= $this->getServiceClass($data, $supertype);
                $data['app']['entities'][$scope] ??= $this->getScopeClass($data, $supertype, 'entities', 'Entities');
                $data['app']['repositories'][$scope] ??= $this->getScopeClass($data, $supertype, 'repositories', 'Repositories');
            }
        }

        foreach ($subtypes as $supertype => $scopes) {
            sort($scopes);

            $options = [];
            foreach ($scopes as $scope) {
                $options[$scope] = $this->getSubtypeTypeOption($data, $supertype, $scope);
            }

            $data['entityDefs'][$supertype]['fields']['type'] = array_merge($data['entityDefs'][$supertype]['fields']['type'] ?? [], [
                'type'               => 'enum',
                'options'            => array_values($options),
                'protected'          => true,
                'customizable'       => false,
                'massUpdateDisabled' => true,
                'duplicateIgnore'    => true,
            ]);

            $data['scopes'][$supertype]['hasSubtypes'] = true;
            $data['scopes'][$supertype]['subtypeScopes'] = array_flip($options);

            foreach ($scopes as $scope) {
                $this->addSupertypeFieldsToSubtype($data, $supertype, $scope);

                $data['entityDefs'][$scope]['fields']['type']['default'] = $options[$scope];

                foreach (['relationshipPanels', 'detailActions', 'listActions'] as $key) {
                    $value = array_merge($data['clientDefs'][$supertype][$key] ?? [], $data['clientDefs'][$scope][$key] ?? []);
                    if (!empty($value)) {
                        $data['clientDefs'][$scope][$key] = $value;
                    }
                }
            }

            if (($data['scopes'][$supertype]['type'] ?? null) !== 'ReferenceData') {
                $this->prepareSubtypeFields($data, $supertype, $scopes);
            }
        }
    }

    protected function prepareSubtypeFields(array &$data, string $supertype, array $subtypes): void
    {
        $data['scopes'][$supertype]['hasSubtypeFields'] = true;

        $data['clientDefs'][$supertype]['layoutAddFieldsActions']['subtypeFields'] = [
            'label'       => 'addSubtypeField',
            'view'        => 'views/modals/select-subtype-field',
            'layoutTypes' => ['list', 'selection'],
        ];

        $filterGroup = [
            'label'    => 'Subtype Fields',
            'addLabel' => 'addSubtypeField',
            'view'     => 'views/modals/select-subtype-field',
            'fields'   => [],
        ];

        foreach ($subtypes as $subtype) {
            foreach ($data['entityDefs'][$subtype]['fields'] ?? [] as $field => $fieldDefs) {
                if (
                    empty($fieldDefs['type'])
                    || $field === 'id'
                    || !empty($fieldDefs['supertypeField'])
                    || !empty($fieldDefs['notStorable'])
                    || !empty($fieldDefs['filterDisabled'])
                    || in_array($fieldDefs['type'], MetadataUtil::SUBTYPE_FIELD_UNSUPPORTED_TYPES, true)
                ) {
                    continue;
                }

                $name = "{$subtype}_{$field}";
                $filterGroup['fields'][$name] = [
                    'type' => $fieldDefs['type'],
                    'defs' => MetadataUtil::prepareSubtypeFieldDefs(
                        $name,
                        $fieldDefs,
                        $data['entityDefs'][$subtype]['links'][$field] ?? []
                    ),
                ];
            }
        }

        if (!empty($filterGroup['fields'])) {
            $data['clientDefs'][$supertype]['queryBuilderFilterGroups']['subtypeFields'] = $filterGroup;
        }
    }

    protected function getSubtypeTypeOption(array $data, string $supertype, string $subtype): string
    {
        return (string)($data['scopes'][$subtype]['typeOption'] ?? lcfirst(substr($subtype, strlen($supertype . 'Type'))));
    }

    protected function getServiceClass(array $data, string $scope): string
    {
        if (!empty($data['app']['services'][$scope])) {
            return $data['app']['services'][$scope];
        }

        $module = $data['scopes'][$scope]['module'] ?? 'Atro';
        foreach (["\\$module\\Services\\$scope", "\\Atro\\Services\\$scope", "\\Espo\\Services\\$scope"] as $className) {
            if (class_exists($className)) {
                return $className;
            }
        }

        return "\\Atro\\Core\\Templates\\Services\\" . $data['scopes'][$scope]['type'];
    }

    protected function getScopeClass(array $data, string $scope, string $appKey, string $folder): string
    {
        if (!empty($data['app'][$appKey][$scope])) {
            return $data['app'][$appKey][$scope];
        }

        $className = Util::normilizeClassName(ucfirst($scope));
        foreach (array_unique([$data['scopes'][$scope]['module'] ?? 'Atro', 'Atro']) as $namespace) {
            if (class_exists("\\$namespace\\$folder\\$className")) {
                return "\\$namespace\\$folder\\$className";
            }
        }

        return "\\Atro\\Core\\Templates\\$folder\\" . $data['scopes'][$scope]['type'];
    }

    protected function addSupertypeFieldsToSubtype(array &$data, string $supertype, string $subtype): void
    {
        $skipOrmDefs = ($data['scopes'][$supertype]['type'] ?? null) !== 'ReferenceData';

        foreach ($data['entityDefs'][$supertype]['fields'] ?? [] as $field => $fieldDefs) {
            if (empty($fieldDefs['type'])) {
                continue;
            }

            $subtypeFieldDefs = $data['entityDefs'][$subtype]['fields'][$field] ?? null;
            if (!empty($subtypeFieldDefs['type'])) {
                continue;
            }

            if (is_array($subtypeFieldDefs)) {
                $fieldDefs = array_merge($fieldDefs, $subtypeFieldDefs);
            }

            $fieldDefs['supertypeField'] = true;
            $fieldDefs['customizable'] = false;
            $fieldDefs['emHidden'] = true;
            $fieldDefs['unique'] = false;
            if ($skipOrmDefs) {
                $fieldDefs['skipOrmDefs'] = true;
            }

            $data['entityDefs'][$subtype]['fields'][$field] = $fieldDefs;

            if (!empty($linkDefs = $data['entityDefs'][$supertype]['links'][$field] ?? null)) {
                if ($fieldDefs['type'] !== 'linkMultiple') {
                    unset($linkDefs['foreign']);
                }
                if ($skipOrmDefs) {
                    $linkDefs['skipOrmDefs'] = true;
                }
                $data['entityDefs'][$subtype]['links'][$field] = $linkDefs;
            }
        }
    }

    protected function getDerivativeForeignName(array &$usedForeigns, string $scope, string $targetEntity, string $fieldName): string
    {
        $foreign = lcfirst($scope) . 'sDerivatives';

        if (isset($usedForeigns[$targetEntity][$foreign]) && $usedForeigns[$targetEntity][$foreign] !== $fieldName) {
            $foreign .= ucfirst($fieldName);
        }

        $usedForeigns[$targetEntity][$foreign] = $fieldName;

        return $foreign;
    }

    protected function prepareDerivatives(array &$data): void
    {
        if (!$this->getConfig()->get('isInstalled', false)) {
            return;
        }

        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (empty($scopeDefs['primaryEntityId'])) {
                continue;
            }

            $primaryEntity  = $scopeDefs['primaryEntityId'];
            $excludedFields = [];
            $usedForeigns   = [];
            $relationSides  = $this->getRelationEntitySides($data, $primaryEntity);

            if (!empty($relationSides)) {
                $this->prepareRelationDerivativeDefs($data, $scope, $relationSides);
            }

            // clone entity defs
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

                    // for oneToMany relation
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

                    // for manyToMany relation
                    if (!empty($linkDefs['relationName'])) {
                        // for manyToMany relation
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
            $data['scopes'][$scope] = array_merge(
                empty($relationSides) ? $data['scopes'][$primaryEntity] : $this->getRelationDerivativeScopeDefs($data['scopes'][$primaryEntity] ?? []),
                $derivativeOverride
            );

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

            $primaryClientDefs = empty($relationSides) ? ($data['clientDefs'][$primaryEntity] ?? []) : $this->getRelationTemplate('clientDefs');

            $data['clientDefs'][$scope] = array_merge($primaryClientDefs, [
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

            // add link to the primary entity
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

    protected function getRelationEntitySides(array $data, string $relationEntity): array
    {
        if (($data['scopes'][$relationEntity]['type'] ?? 'Relation') !== 'Relation') {
            return [];
        }

        $sides = [];
        foreach ($data['entityDefs'] ?? [] as $entityName => $entityDefs) {
            foreach ($entityDefs['links'] ?? [] as $linkDefs) {
                if (!empty($linkDefs['relationName']) && !empty($linkDefs['entity']) && ucfirst($linkDefs['relationName']) === $relationEntity) {
                    $sides[$entityName]         = true;
                    $sides[$linkDefs['entity']] = true;
                }
            }
        }

        return count($sides) === 2 ? array_keys($sides) : [];
    }

    protected function prepareRelationDerivativeDefs(array &$data, string $scope, array $sides): void
    {
        $template = $this->getRelationTemplate('entityDefs');

        $data['entityDefs'][$scope] = Util::merge($template, $data['entityDefs'][$scope] ?? []);

        foreach ($sides as $sideEntity) {
            $fieldName = lcfirst($sideEntity);

            $data['entityDefs'][$scope]['fields'][$fieldName] = array_merge([
                'type'     => 'link',
                'required' => false,
            ], $data['entityDefs'][$scope]['fields'][$fieldName] ?? []);

            $data['entityDefs'][$scope]['links'][$fieldName] = array_merge([
                'type'   => 'belongsTo',
                'entity' => $sideEntity,
            ], $data['entityDefs'][$scope]['links'][$fieldName] ?? []);
        }
    }

    protected function getRelationDerivativeScopeDefs(array $primaryScopeDefs): array
    {
        $template = $this->getRelationTemplate('scopes');

        return array_merge($template, $primaryScopeDefs, [
            'type'            => 'Base',
            'hasOwner'        => false,
            'hasAssignedUser' => false,
            'hasTeam'         => false,
        ]);
    }

    protected function getRelationTemplate(string $type): array
    {
        $file = dirname(__DIR__) . ($type === 'scopes' ? '/Core/Templates/Metadata/Base/scopes.json' : "/Core/Templates/Metadata/Relation/{$type}.json");

        return json_decode(file_get_contents($file), true) ?? [];
    }

    protected function getDerivativeIndexes(array $indexes, array $excludedFields): array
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

    protected function getDerivativeCollection(array $collection, array $excludedFields): array
    {
        if (in_array($collection['sortBy'] ?? null, $excludedFields, true)) {
            unset($collection['sortBy'], $collection['asc']);
        }

        if (!empty($collection['textFilterFields'])) {
            $collection['textFilterFields'] = array_values(array_diff($collection['textFilterFields'], $excludedFields));
        }

        return $collection;
    }

    protected function prepareMetadataViaMatchings(array &$data): void
    {
        if (!$this->getConfig()->get('isInstalled', false)) {
            return;
        }

        $matchings = $this->getDataManager()->getCacheData('matchings');
        if ($matchings === null) {
            try {
                $matchings = $this->getDbal()->createQueryBuilder()
                    ->select('id, number, type, entity, master_entity, is_active')
                    ->from('matching')
                    ->where('deleted=:false')
                    ->andWhere('number IS NOT NULL')
                    ->andWhere('type IS NOT NULL')
                    ->andWhere('entity IS NOT NULL')
                    ->andWhere('master_entity IS NOT NULL')
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->fetchAllAssociative();
            } catch (\Throwable) {
                $matchings = [];
            }
            $this->getDataManager()->setCacheData('matchings', $matchings);
        }

        foreach ($matchings as $matching) {
            $data['app']['matchings'][$matching['id']] = [
                'masterEntity' => $matching['master_entity'],
                'isActive'     => !empty($matching['is_active']),
            ];

            if ($matching['type'] === 'duplicate') {
                $data['scopes'][$matching['entity']]['matchDuplicates']                                                     = true;
                $data['entityDefs'][$matching['entity']]['fields'][MatchingRepository::prepareFieldName($matching['entity'], $matching['type'])] = [
                    'type'                 => 'datetime',
                    "layoutListDisabled"   => true,
                    "layoutDetailDisabled" => true,
                    "massUpdateDisabled"   => true,
                    "filterDisabled"       => true,
                    "importDisabled"       => true,
                    "exportDisabled"       => true,
                    "emHidden"             => true
                ];

            } elseif ($matching['type'] === 'masterRecord') {
                $data['scopes'][$matching['entity']]['matchMasterRecords']                                                  = true;
                $data['entityDefs'][$matching['entity']]['fields'][MatchingRepository::prepareFieldName($matching['entity'], $matching['type'])] = [
                    'type'                 => 'datetime',
                    "layoutListDisabled"   => true,
                    "layoutDetailDisabled" => true,
                    "massUpdateDisabled"   => true,
                    "filterDisabled"       => true,
                    "importDisabled"       => true,
                    "exportDisabled"       => true,
                    "emHidden"             => true
                ];
            }
        }

        $clusterScopeSet = [];
        foreach ($data['scopes'] ?? [] as $sourceEntity => $defs) {
            if (!empty($defs['matchDuplicates']) || !empty($defs['matchMasterRecords'])) {
                $clusterScopeSet[$sourceEntity] = true;
                if (!empty($defs['primaryEntityId'])) {
                    $clusterScopeSet[$defs['primaryEntityId']] = true;
                }
            }
        }

        foreach ($data['scopes'] ?? [] as $sourceEntity => $defs) {
            if (!empty($clusterScopeSet[$sourceEntity])) {
                $data['entityDefs'][$sourceEntity]['fields']['cluster'] = [
                    'type'               => 'link',
                    'notStorable'        => true,
                    'protected'          => true,
                    "massUpdateDisabled" => true,
                    "importDisabled"     => true,
                    "exportDisabled"     => true,
                    "emHidden"           => true
                ];
                $data['entityDefs'][$sourceEntity]['links']['cluster']  = [
                    'type'        => 'belongsTo',
                    'entity'      => 'Cluster',
                    'skipOrmDefs' => true,
                ];
            }
        }

        foreach ($data['app']['matchingRuleTypes'] ?? [] as $type => $typeDefs) {
            $className = $typeDefs['className'] ?? null;
            if (!$className || !class_exists($className)) {
                continue;
            }

            $data['app']['matchingRules'][$type] = [
                'fieldTypes' => $className::getSupportedFieldTypes(),
            ];
        }

        foreach ($data['app']['blockingRuleTypes'] ?? [] as $type => $typeDefs) {
            $className = $typeDefs['className'] ?? null;
            if (!$className || !class_exists($className)) {
                continue;
            }

            $data['app']['blockingRules'][$type] = [
                'fieldTypes' => $className::getSupportedFieldTypes(),
            ];
        }
    }

    protected function addThumbnailFieldsByTypesToFile(array &$data): void
    {
        if (empty($data['app'])) {
            return;
        }

        foreach ($data['app']['thumbnailTypes'] ?? [] as $size => $params) {
            $field = File::prepareThumbnailUrlFieldName($size);

            if (empty($data['entityDefs']['File']['fields'][$field])) {
                $data['entityDefs']['File']['fields'][$field] = [
                    'type'                     => 'url',
                    'view'                     => 'views/file/fields/thumbnail',
                    'size'                     => $size,
                    'notStorable'              => true,
                    'readOnly'                 => true,
                    'layoutMassUpdateDisabled' => true,
                    'filterDisabled'           => true,
                    'importDisabled'           => true,
                    'openApiEnabled'           => true
                ];
            }
        }
    }

    protected function isSystemUpdating(): bool
    {
        return \Atro\Core\Application::isSystemUpdating();
    }

    private function getLocaleLanguageCodes(): array
    {
        $codes = [];

        $localePath = ReferenceData::DIR_PATH . '/Locale.json';
        if (file_exists($localePath)) {
            foreach ((json_decode(file_get_contents($localePath), true) ?? []) as $locale) {
                if (!empty($locale['languageCode'])) {
                    $codes[$locale['languageCode']] = true;
                }
            }
        }

        $languagePath = ReferenceData::DIR_PATH . '/Language.json';
        if (file_exists($languagePath)) {
            foreach ((json_decode(file_get_contents($languagePath), true) ?? []) as $language) {
                if (!empty($language['code'])) {
                    $codes[$language['code']] = true;
                }
            }
        }

        return array_keys($codes);
    }
}
