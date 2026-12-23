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
use Atro\MetadataSources\DataPipelines as DataPipelinesSource;

final class PrepareBaseDefinitions implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 100;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->prepareSubtypeScopes($metadata);
        $this->addFollowers($metadata);
        $this->prepareUserProfile($metadata);
        $this->addDataPipelines($metadata);
    }

    private function prepareSubtypeScopes(array &$data): void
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

    private function addFollowers(array &$data): void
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

    private function prepareUserProfile(array &$data): void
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

    private function addDataPipelines(array &$data): void
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return;
        }

        $res = $this->context->getSource(DataPipelinesSource::class);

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
}
