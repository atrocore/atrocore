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
use Atro\MetadataSources\NotificationRules as NotificationRulesSource;

final class AddNotificationTransportsAndRules implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 2100;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->addTransportFields($metadata);
        $this->addNotificationRules($metadata);
    }

    private function addTransportFields(array &$data): void
    {
        foreach (array_keys($data['app']['notificationTransports'] ?? []) as $transport) {
            $data['entityDefs']['NotificationRule']['fields'][$transport . 'Active'] = [
                "type"         => "bool",
                "virtualField" => true,
                "notStorable"  => true
            ];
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

    private function addNotificationRules(array &$data): void
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return;
        }

        $cachedData = $this->context->getSource(NotificationRulesSource::class);

        $data['app']['activeNotificationProfilesIds'] = $cachedData['notificationProfilesIds'];

        foreach ($cachedData['notificationRules'] as $notificationRule) {
            if (!empty($notificationRule['entity'])) {
                $data['scopes'][$notificationRule['entity']]['notificationRuleIdByOccurrence'][$notificationRule['occurrence']][] = $notificationRule['id'];
            } else {
                $data['app']['globalNotificationRuleIdByOccurrence'][$notificationRule['occurrence']][] = $notificationRule['id'];
            }
        }
    }
}
