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

final class AddPersonalDataEntities implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 2000;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->addPersonalDataEntities($metadata);
    }

    private function addPersonalDataEntities(array &$data): void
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
}
