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
use Atro\MetadataSources\CustomActions;
use Atro\MetadataSources\CustomConditionTypes;
use Atro\MetadataSources\DynamicActions as DynamicActionsSource;
use Atro\MetadataSources\PreviewTemplates as PreviewTemplatesSource;

final class RegisterActions implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 2500;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->addPreviewTemplates($metadata);
        $this->addCustomActions($metadata);
        $this->addCustomConditionTypes($metadata);
        $this->addDynamicActions($metadata);
    }

    private function addPreviewTemplates(array &$data): void
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return;
        }

        $previewTemplates = $this->context->getSource(PreviewTemplatesSource::class);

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

    private function addCustomActions(array &$data): void
    {
        $handlers = [];
        $bulkHandlers = [];

        foreach ($this->context->getSource(CustomActions::class) as $name => $action) {
            if ($action['bulk']) {
                $bulkHandlers[] = $name;
            }

            $handlers[] = $name;
            $data['app']['actionCustomHandlers'][$name] = $action;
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

    private function addCustomConditionTypes(array &$data): void
    {
        foreach ($this->context->getSource(CustomConditionTypes::class) as $type => $conditionType) {
            $data['app']['conditionsTypes'][$type] = $conditionType;
        }
    }

    private function addDynamicActions(array &$data): void
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return;
        }

        $actions = $this->context->getSource(DynamicActionsSource::class);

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
}
