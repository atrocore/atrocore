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
use Atro\Core\Utils\Metadata as MetadataUtil;
use Atro\Core\Utils\Util;

final class BuildSubtypeEntities implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 1100;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->removeUnavailableSetAction($metadata);
        $this->prepareSubtypes($metadata);
    }

    private function removeUnavailableSetAction(array &$data): void
    {
        if (!empty($data['app']['actionTypes']['set'])) {
            return;
        }

        unset($data['scopes']['ActionTypeSet'], $data['entityDefs']['ActionTypeSet'], $data['clientDefs']['ActionTypeSet']);
    }

    private function prepareSubtypes(array &$data): void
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

    private function getServiceClass(array $data, string $scope): string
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

    private function getScopeClass(array $data, string $scope, string $appKey, string $folder): string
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

    private function getSubtypeTypeOption(array $data, string $supertype, string $subtype): string
    {
        return (string)($data['scopes'][$subtype]['typeOption'] ?? lcfirst(substr($subtype, strlen($supertype . 'Type'))));
    }

    private function addSupertypeFieldsToSubtype(array &$data, string $supertype, string $subtype): void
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

    private function prepareSubtypeFields(array &$data, string $supertype, array $subtypes): void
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
}
