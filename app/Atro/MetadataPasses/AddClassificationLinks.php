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

final class AddClassificationLinks implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 2300;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->addClassificationAttributeNames($metadata);
        $this->addClassificationToEntity($metadata);
    }

    private function addClassificationAttributeNames(array &$data): void
    {
        if (empty($this->context->getConfig('isMultilangActive'))) {
            return;
        }

        if (empty($locales = $this->context->getConfig('inputLanguageList', []))) {
            return;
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
    }

    private function addClassificationToEntity(array &$data): void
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
}
