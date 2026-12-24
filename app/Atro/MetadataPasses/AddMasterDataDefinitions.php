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
use Atro\MetadataSources\Matchings as MatchingsSource;
use Atro\Repositories\Matching as MatchingRepository;

final class AddMasterDataDefinitions implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 2400;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->prepareMatchings($metadata);
    }

    private function prepareMatchings(array &$data): void
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return;
        }

        $matchings = $this->context->getSource(MatchingsSource::class);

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
}
