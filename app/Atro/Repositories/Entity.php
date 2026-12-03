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

namespace Atro\Repositories;

use Atro\Core\EventManager\Event;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Conflict;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Templates\Repositories\ReferenceData;
use Atro\Core\Utils\Util;
use Atro\Core\DataManager;
use Atro\DTOs\TranslationKeyDTO;
use Espo\ORM\Entity as OrmEntity;
use Espo\ORM\EntityCollection;

class Entity extends ReferenceData
{
    public const RESERVED_WORDS = [
        'abstract',
        'and',
        'array',
        'as',
        'break',
        'callable',
        'case',
        'catch',
        'class',
        'clone',
        'const',
        'continue',
        'declare',
        'default',
        'die',
        'do',
        'echo',
        'else',
        'elseif',
        'empty',
        'enddeclare',
        'endfor',
        'endforeach',
        'endif',
        'endswitch',
        'endwhile',
        'eval',
        'exit',
        'extends',
        'final',
        'for',
        'foreach',
        'function',
        'global',
        'goto',
        'if',
        'implements',
        'include',
        'include_once',
        'instanceof',
        'insteadof',
        'interface',
        'isset',
        'list',
        'namespace',
        'new',
        'or',
        'print',
        'private',
        'protected',
        'public',
        'require',
        'require_once',
        'return',
        'static',
        'switch',
        'throw',
        'trait',
        'try',
        'unset',
        'use',
        'var',
        'while',
        'xor',
        'common'
    ];

    /**
     * Fields reserved in a supertype for the generated "supertype" link of its subtypes.
     */
    public const SUBTYPE_RESERVED_FIELDS = ['supertype'];

    /**
     * Parameters of a subtype that can be changed after creation. All other features belong to the supertype.
     */
    public const SUBTYPE_EDITABLE_FIELDS = ['name', 'namePlural', 'iconClass', 'description'];

    /**
     * Fields and relations generated for an entity with the enabled tree.
     */
    public const TREE_RESERVED_FIELDS = ['parent', 'children'];

    protected ?array $boolFields = null;
    protected function getEntityById($id)
    {
        $item = $this->prepareItem($id);
        if (!empty($item) && $this->isItemOfSubtype($item)) {
            $entity = $this->getEntityFactory()->create($this->entityName);
            $entity->set($item);
            $this->prepareVirtualFields($entity);
            $entity->setAsFetched();
            $this->exposeSubtypeFields($entity, $item);

            return $entity;
        }

        return null;
    }

    public function findRelated(OrmEntity $entity, string $link, array $selectParams): EntityCollection
    {
        if ($link === 'fields') {
            $selectParams['whereClause'] = [['entityId=' => $entity->get('id')]];
            return $this->getEntityManager()->getRepository('EntityField')->find($selectParams);
        }

        if ($link === 'uniqueIndexes') {
            $selectParams['whereClause'] = [['entityId=' => $entity->get('id')]];
            return $this->getEntityManager()->getRepository('EntityUniqueIndex')->find($selectParams);
        }

        return parent::findRelated($entity, $link, $selectParams);
    }

    public function countRelated(OrmEntity $entity, string $relationName, array $params = []): int
    {
        if (in_array($relationName, ['fields', 'uniqueIndexes', 'subtypes'], true)) {
            $params['offset'] = 0;
            $params['limit']  = \PHP_INT_MAX;
            return count($this->findRelated($entity, $relationName, $params));
        }

        return parent::countRelated($entity, $relationName, $params);
    }

    protected function prepareItem(string $code, array $row = null): ?array
    {
        if ($row === null) {
            $row = $this->getMetadata()->get("scopes.$code");
        }

        // a scope without a type is not an entity
        if (empty($row['type']) || !empty($row['emHidden'])) {
            return null;
        }

        if ($this->boolFields === null) {
            $this->boolFields = [];
            foreach ($this->getMetadata()->get(['entityDefs', $this->entityName, 'fields']) as $field => $defs) {
                if ($defs['type'] === 'bool') {
                    $this->boolFields[] = $field;
                }
            }
        }

        foreach ($this->boolFields as $boolField) {
            $row[$boolField] = !empty($row[$boolField]);
        }

        // the supertype of the entity is the "supertypeEntity" field
        $res = array_merge(array_diff_key($row, ['supertypeId' => true]), [
            'id'                    => $code,
            'code'                  => $code,
            'supertypeEntityId'     => $row['supertypeId'] ?? null,
            'name'                  => $this->translate($code, 'scopeNames'),
            'namePlural'            => $this->translate($code, 'scopeNamesPlural'),
            'description'           => $this->getLanguage()->findTranslation(new TranslationKeyDTO('Global', empty($row['supertypeId']) ? 'scopeDescriptions' : 'subtypeDescriptions', $code)),
            'iconClass'             => $this->getMetadata()->get(['clientDefs', $code, 'iconClass']),
            'kanbanViewMode'        => $this->getMetadata()->get(['clientDefs', $code, 'kanbanViewMode']),
            'quickActions'          => $this->getMetadata()->get(['clientDefs', $code, 'quickActions'], []),
            'clearDeletedAfterDays' => $this->getMetadata()->get(['scopes', $code, 'clearDeletedAfterDays'], 60),
            'color'                 => $this->getMetadata()->get(['clientDefs', $code, 'color']),
            'sortBy'                => $this->getMetadata()->get(['entityDefs', $code, 'collection', 'sortBy']),
            'sortDirection'         => $this->getMetadata()->get(['entityDefs', $code, 'collection', 'asc']) ? 'asc' : 'desc',
        ]);

        return $this->getEventManager()->dispatch('EntityEntity', 'afterPrepareItem', new Event(['result' => $res]))->getArgument('result');
    }

    protected function getAllItems(array $params = []): array
    {
        $this->getLanguage()->preload();

        $scopeTypes = $params['whereClause'][0]['type'] ?? null;

        $canHasAttributes         = false;
        $canHasClassifications    = false;
        $canHasComponents         = false;
        $canHasAssociates         = false;
        $primaryEntityId          = null;
        $supertypeId              = null;
        $onlyForDerivativeEnabled = false;

        $notContributorOrChangeRequestDerivative = false;
        $onlyBaseAndHierarchyTypes               = false;
        $notPrimaryOfContributorDerivative       = false;
        $onlyConsolidation       = false;
        $canBeSupertype          = false;
        foreach ($params['whereClause'] ?? [] as $item) {
            if (!empty($item['canHasAttributes'])) {
                $canHasAttributes = true;
            }

            if (!empty($item['canHasClassifications'])) {
                $canHasClassifications = true;
            }

            if (!empty($item['canHasComponents'])) {
                $canHasComponents = true;
            }

            if (!empty($item['canHasAssociates'])) {
                $canHasAssociates = true;
            }

            if (!empty($item['onlyForDerivativeEnabled'])) {
                $onlyForDerivativeEnabled = true;
            }

            if (!empty($item['notContributorOrChangeRequestDerivative'])) {
                $notContributorOrChangeRequestDerivative = true;
            }

            if (!empty($item['onlyBaseAndHierarchyTypes'])) {
                $onlyBaseAndHierarchyTypes = true;
            }

            if (!empty($item['onlyConsolidation'])) {
                $onlyConsolidation = true;
            }

            if (!empty($item['notPrimaryOfContributorDerivative'])) {
                $notPrimaryOfContributorDerivative = true;
            }

            if (!empty($item['canBeSupertype'])) {
                $canBeSupertype = true;
            }

            if (!empty($item['primaryEntityId='])) {
                $primaryEntityId = $item['primaryEntityId='];
            } elseif (!empty($item['primaryEntityId'])) {
                $primaryEntityId = $item['primaryEntityId'];
            }

            if (!empty($item['supertypeEntityId='])) {
                $supertypeId = $item['supertypeEntityId='];
            } elseif (!empty($item['supertypeEntityId'])) {
                $supertypeId = $item['supertypeEntityId'];
            }
        }

        $primaryOfContributorDerivative = [];
        if ($notPrimaryOfContributorDerivative || $onlyConsolidation) {
            foreach ($this->getMetadata()->get('scopes', []) as $scopeDefs) {
                if (!empty($scopeDefs['primaryEntityId']) && ($scopeDefs['role'] ?? null) === 'contributor') {
                    $primaryOfContributorDerivative[$scopeDefs['primaryEntityId']] = true;
                }
            }
        }

        $items = [];
        foreach ($this->getMetadata()->get('scopes', []) as $code => $row) {
            if (!empty($row['emHidden']) || (!empty($scopeTypes) && !empty($row['type']) && !in_array($row['type'], $scopeTypes))) {
                continue;
            }

            if ($canHasAttributes && (empty($row['hasAttribute']) || !empty($row['primaryEntityId']))) {
                continue;
            }

            if ($canHasClassifications && (empty($row['hasClassification']) || !empty($row['primaryEntityId']))) {
                continue;
            }

            if ($canHasComponents && empty($row['hasComponent'])) {
                continue;
            }

            if ($canHasAssociates && empty($row['hasAssociate'])) {
                continue;
            }

            if (!empty($primaryEntityId) && (empty($row['primaryEntityId']) || $primaryEntityId !== $row['primaryEntityId'])) {
                continue;
            }

            if (!empty($supertypeId) && (($row['type'] ?? null) !== 'Subtype' || ($row['supertypeId'] ?? null) !== $supertypeId)) {
                continue;
            }

            if ($onlyForDerivativeEnabled && ((empty($row['isCustom']) && empty($row['derivativeEnabled'])) || !empty($row['primaryEntityId']) || ($row['type'] ?? null) === 'Subtype')) {
                continue;
            }

            if ($canBeSupertype && (($row['type'] ?? null) !== 'Base' || !empty($row['primaryEntityId']))) {
                continue;
            }

            if ($notContributorOrChangeRequestDerivative
                && !empty($row['primaryEntityId'])
                && in_array($row['role'] ?? null, ['contributor', 'changeRequest'], true)) {
                continue;
            }

            if ($onlyBaseAndHierarchyTypes && !in_array($row['type'] ?? null, ['Base', 'Hierarchy'], true)) {
                continue;
            }

            if ($notPrimaryOfContributorDerivative && isset($primaryOfContributorDerivative[$code])) {
                continue;
            }

            if ($onlyConsolidation && !isset($primaryOfContributorDerivative[$code])) {
                continue;
            }

            if (!empty($item = $this->prepareItem($code, $row))) {
                $items[] = $item;
            }
        }

        return $items;
    }

    public function insertEntity(OrmEntity $entity): bool
    {
        if (!preg_match('/^[A-Z][A-Za-z0-9]*$/', $entity->get('code'))) {
            throw new BadRequest("Code is invalid.");
        }

        if ($this->getMetadata()->get('scopes.' . $entity->get('code'))) {
            throw new Conflict("Entity '{$entity->get('code')}' is already exists.");
        }

        if (in_array(strtolower($entity->get('code')), self::RESERVED_WORDS)) {
            throw new Conflict("Entity name '{$entity->get('code')}' is not allowed.");
        }

        // create derived entity
        if (!empty($entity->get('primaryEntityId'))) {
            if ($entity->get('role') !== 'base') {
                foreach ($this->getMetadata()->get('scopes', []) as $scopeDefs) {
                    if (!empty($scopeDefs['primaryEntityId']) && $scopeDefs['primaryEntityId'] === $entity->get('primaryEntityId')) {
                        $role = $scopeDefs['role'] ?? 'base';
                        if ($entity->get('role') === $role) {
                            throw new BadRequest($this->getLanguage()->translate('derivativeWithSuchRoleExists', 'exceptions', 'Entity'));
                        }
                    }
                }
            }

            $data = [
                'primaryEntityId' => $entity->get('primaryEntityId'),
                'role'            => $entity->get('role'),
                'isCustom'        => true
            ];

            file_put_contents("data/metadata/scopes/{$entity->get('code')}.json", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            if (!empty($entity->get('iconClass'))) {
                $this->getMetadata()->set('clientDefs', $entity->get('code'), ['iconClass' => $entity->get('iconClass')]);
                $this->getMetadata()->save();
            }

            $this->getTranslationRepository()->setTranslation('Global', 'scopeNames', $entity->get('code'), $entity->get('name'));
            $this->getTranslationRepository()->setTranslation('Global', 'scopeNamesPlural', $entity->get('code'), $entity->get('namePlural'));

            if (!empty($entity->get('description'))) {
                $this->getTranslationRepository()->setTranslation('Global', 'scopeDescriptions', $entity->get('code'), $entity->get('description'));
            }

            $this->getDataManager()->rebuild();

            $entity->id = $entity->get('code');

            return true;
        }

        // copy default layouts
        $layoutsPath = CORE_PATH . "/Atro/Core/Templates/Layouts/{$entity->get('type')}";
        if (is_dir($layoutsPath)) {
            Util::createDir("data/layouts/{$entity->get('code')}");
            foreach (scandir($layoutsPath) as $fileName) {
                if (in_array($fileName, ['.', '..']) || !is_file("$layoutsPath/$fileName")) {
                    continue;
                }
                file_put_contents(
                    "data/layouts/{$entity->get('code')}/$fileName",
                    file_get_contents("$layoutsPath/$fileName")
                );
            }
        }

        // copy default metadata
        foreach (['clientDefs', 'entityDefs', 'scopes'] as $type) {
            $entityType = $entity->get('type');
            $filePath   = CORE_PATH . "/Atro/Core/Templates/Metadata/{$entityType}/$type.json";
            if (!file_exists($filePath)) {
                continue;
            }
            $contents = file_get_contents($filePath);
            if ($entity->get('type') === 'Hierarchy' && $type === 'entityDefs') {
                $contents = str_replace('{entityType}', $entity->get('code'), $contents);
            }
            Util::createDir("data/metadata/{$type}");
            file_put_contents("data/metadata/$type/{$entity->get('code')}.json", $contents);
        }

        $entity->id = $entity->get('code');
        $entity->set('isCustom', true);
        $entity->set('customizable', true);

        // update metadata
        $this->updateScope($entity, [], true);

        // a subtype is available on UI only via its supertype
        if ($entity->get('type') === 'Subtype') {
            return true;
        }

        // update config
        foreach (['quickCreateList', 'tabList'] as $key) {
            $list = $this->getConfig()->get($key, []);
            if (!in_array($entity->get('code'), $list)) {
                $list[] = $entity->get('code');
            }
            $this->getConfig()->set($key, $list);
        }
        $this->getConfig()->save();

        return true;
    }

    public function updateEntity(OrmEntity $entity): bool
    {
        if ($entity->isAttributeChanged('code')) {
            throw new BadRequest("Code cannot be changed.");
        }

        if ($entity->isAttributeChanged('type')) {
            throw new BadRequest("Type cannot be changed.");
        }

        $loadedData = json_decode(json_encode($this->getMetadata()->loadData(true)), true);
        $isCustom   = !empty($this->getMetadata()->get(['scopes', $entity->get('code'), 'isCustom']));

        $this->updateScope($entity, $loadedData, $isCustom);

        return true;
    }

    protected function updateScope(OrmEntity $entity, array $loadedData, bool $isCustom): void
    {
        $saveMetadata = $isCustom;

        foreach ($entity->toArray() as $field => $value) {
            if ($this->getMetadata()->get(['entityDefs', $this->entityName, 'fields', $field, 'notStorable'])) {
                continue;
            }

            // the link to the supertype record is technical, the supertype of a subtype entity is stored as "supertypeId"
            if (!$entity->isAttributeChanged($field) || in_array($field, ['id', 'code', 'supertypeId', 'supertypeName', 'supertypeEntityName'])) {
                continue;
            }

            if ($field === 'supertypeEntityId') {
                $this->getMetadata()->set('scopes', $entity->get('code'), ['supertypeId' => $value]);
                $saveMetadata = true;
                continue;
            }

            if (in_array($field, ['iconClass', 'color', 'kanbanViewMode', 'quickActions'])) {
                $loadedVal = $loadedData['clientDefs'][$entity->get('code')][$field] ?? null;
                if ($loadedVal === $entity->get($field)) {
                    $this->getMetadata()->delete('clientDefs', $entity->get('code'), [$field]);
                } else {
                    $this->getMetadata()->set('clientDefs', $entity->get('code'), [$field => $entity->get($field)]);
                }
                $saveMetadata = true;
            } elseif (in_array($field, ['name', 'namePlural'])) {
                $category = $field === 'namePlural' ? 'scopeNamesPlural' : 'scopeNames';
                $this->getTranslationRepository()->setTranslation('Global', $category, $entity->get('code'), $entity->get($field));
            } elseif ($field === 'description') {
                $category = empty($entity->get('supertypeEntityId')) ? 'scopeDescriptions' : 'subtypeDescriptions';
                if (!empty($entity->get($field)) || !empty($this->getTranslationRepository()->getTranslation('Global', $category, $entity->get('code')))) {
                    $this->getTranslationRepository()->setTranslation('Global', $category, $entity->get('code'), (string)$entity->get($field));
                }
            } elseif ($field === 'sortBy') {
                $loadedVal = $loadedData['entityDefs'][$entity->get('code')]['collection']['sortBy'] ?? null;
                if ($loadedVal === $entity->get($field)) {
                    $this->getMetadata()->delete('entityDefs', $entity->get('code'), ['collection.sortBy']);
                } else {
                    $this->getMetadata()->set('entityDefs', $entity->get('code'), [
                        'collection' => [
                            'sortBy' => $entity->get($field)
                        ]
                    ]);
                }
                $saveMetadata = true;
            } elseif ($field === 'sortDirection') {
                $loadedVal = $loadedData['entityDefs'][$entity->get('code')]['collection']['asc'] ?? null;
                $asc       = $entity->get($field) === 'asc';
                if ($loadedVal === $asc) {
                    $this->getMetadata()->delete('entityDefs', $entity->get('code'), ['collection.asc']);
                } else {
                    $this->getMetadata()->set('entityDefs', $entity->get('code'), [
                        'collection' => [
                            'asc' => $asc
                        ]
                    ]);
                }
                $saveMetadata = true;
            } else {
                $loadedVal = $loadedData['scopes'][$entity->get('code')][$field] ?? null;

                if ($loadedVal === $entity->get($field)) {
                    $this->getMetadata()->delete('scopes', $entity->get('code'), [$field]);
                } else {
                    $currentVal = $entity->get($field);
                    $currentVal = is_array($currentVal) && empty($currentVal) ? null : $currentVal;

                    $this->getMetadata()->set('scopes', $entity->get('code'), [$field => $currentVal]);
                }
                $saveMetadata = true;
            }
        }

        if ($saveMetadata) {
            $this->getMetadata()->save();
            $this->getDataManager()->rebuild();
        }
    }

    public function beforeSave(OrmEntity $entity, array $options = [])
    {
        if ($entity->get('type') === 'Hierarchy' && !empty($modifiedExtendedRelations = $entity->get('modifiedExtendedRelations'))) {
            if (!is_array($modifiedExtendedRelations)) {
                $modifiedExtendedRelations = [];
            }

            if (in_array('parents', $modifiedExtendedRelations) && in_array('children', $modifiedExtendedRelations)) {
                throw new BadRequest(str_replace(['{parents}', '{children}'],
                    [$this->getLanguage()->translate('parents', 'fields', $entity->get('code')), $this->getLanguage()->translate('children', 'fields', $entity->get('code'))],
                    $this->getLanguage()->translate('parentsAndChildrenShouldNotBeInModifiedExtendedRelations', 'exceptions', 'Entity')));
            }
        }

        if ($entity->isAttributeChanged('hasAttribute') && empty($entity->get('hasAttribute'))) {
            $attribute = $this->getEntityManager()->getRepository('Attribute')
                ->where(['entityId' => $entity->id])
                ->findOne();

            if (!empty($attribute)) {
                throw new BadRequest($this->getLanguage()->translate('entityAlreadyHasAttributesInUse', 'exceptions', 'Entity'));
            }
        }

        if ($entity->isAttributeChanged('disableAttributeLinking') && $entity->get('disableAttributeLinking')) {
            if ($this->getEntityManager()->getRepository('ClassificationAttribute')->entityHasDirectlyLinkedAttributes($entity->get('code'))) {
                throw new BadRequest($this->getLanguage()->translate('entityHasDirectlyLinkedAttributes', 'exceptions', 'Entity'));
            }
        }

        if (
            $entity->get('hasClassification') && $entity->get('singleClassification')
            && $this->getEntityManager()->getRepository('Classification')->entityHasMultipleClassifications($entity->get('code'))
        ) {
            throw new BadRequest($this->getLanguage()->translate('moreThanOneClassification', 'exceptions'));
        }

        if ($entity->isAttributeChanged('hasAssociate') && !empty($entity->get('hasAssociate')) && !in_array($entity->get('type'), ['Base', 'Hierarchy'])) {
            throw new BadRequest($this->getLanguage()->translate('entityTypeIsNotSuitableForAssociates', 'exceptions', 'Entity'));
        }

        if (!empty($entity->get('primaryEntityId'))) {
            $primaryEntity = $this->get($entity->get('primaryEntityId'));
            if (!empty($primaryEntity) && !empty($primaryEntity->get('primaryEntityId'))) {
                throw new BadRequest($this->getLanguage()->translate('derivativeFromDerivativeNotSupporting', 'exceptions', 'Entity'));
            }
            if (!empty($primaryEntity) && $primaryEntity->get('type') === 'Subtype') {
                throw new BadRequest($this->getLanguage()->translate('derivativeFromSubtypeNotSupporting', 'exceptions', 'Entity'));
            }
        }

        $this->validateSubtype($entity);

        $this->validateTree($entity);

        if ($entity->isAttributeChanged('containsPersonalData') && !$entity->get('containsPersonalData')) {
            $entity->set('isPerson', false);
        }

        parent::beforeSave($entity, $options);
    }

    protected function beforeRemove(OrmEntity $entity, array $options = [])
    {
        if (empty($entity->get('isCustom'))) {
            throw new Forbidden();
        }

        if (!empty($this->getSubtypesIds($entity->get('code')))) {
            throw new BadRequest($this->getLanguage()->translate('entityHasSubtypes', 'exceptions', 'Entity'));
        }

        if ($entity->get('type') === 'Subtype' && $this->subtypeHasRecords($entity->get('code'))) {
            throw new BadRequest($this->getLanguage()->translate('subtypeHasRecords', 'exceptions', 'Entity'));
        }

        $fields = $this->getFieldsWithoutForeignField($entity->get('code'));
        if (!empty($fields)) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('entityIsUsedByFieldsWithoutForeignField', 'exceptions', 'Entity'), implode(', ', $fields)));
        }

        parent::beforeRemove($entity, $options);
    }

    /**
     * The link fields of other entities to the entity, that have no field in the entity. The fields of subtypes,
     * derivatives and relations are the copies of the fields of their entities, so they are skipped.
     */
    protected function getFieldsWithoutForeignField(string $entityName): array
    {
        $result = [];
        foreach ($this->getMetadata()->get('entityDefs', []) as $scope => $entityDefs) {
            if (
                $scope === $entityName
                || in_array($this->getMetadata()->get(['scopes', $scope, 'type']), ['Subtype', 'Relation'], true)
                || !empty($this->getMetadata()->get(['scopes', $scope, 'primaryEntityId']))
            ) {
                continue;
            }

            foreach ($entityDefs['links'] ?? [] as $link => $defs) {
                if (
                    ($defs['entity'] ?? null) === $entityName
                    && empty($defs['foreign'])
                    && in_array($entityDefs['fields'][$link]['type'] ?? null, ['link', 'linkMultiple'], true)
                ) {
                    $result[] = "$scope.$link";
                }
            }
        }

        return $result;
    }

    /**
     * The tree can be enabled only for an entity of type Base, which has no own fields or relations with the names
     * of the generated ones.
     */
    protected function validateTree(OrmEntity $entity): void
    {
        if (empty($entity->get('hasTree')) || !$entity->isAttributeChanged('hasTree')) {
            return;
        }

        if ($entity->get('type') !== 'Base') {
            throw new BadRequest($this->getLanguage()->translate('treeIsAllowedOnlyForBase', 'exceptions', 'Entity'));
        }

        if ($entity->isNew()) {
            return;
        }

        $code = (string)$entity->get('code');
        foreach (self::TREE_RESERVED_FIELDS as $field) {
            if (
                $this->getMetadata()->get(['entityDefs', $code, 'fields', $field]) !== null
                || $this->getMetadata()->get(['entityDefs', $code, 'links', $field]) !== null
            ) {
                throw new BadRequest(sprintf($this->getLanguage()->translate('treeFieldIsReserved', 'exceptions', 'Entity'), $code, $field));
            }
        }
    }

    protected function validateSubtype(OrmEntity $entity): void
    {
        if ($entity->get('type') !== 'Subtype') {
            if (!empty($entity->get('supertypeEntityId'))) {
                throw new BadRequest($this->getLanguage()->translate('supertypeIsAllowedOnlyForSubtype', 'exceptions', 'Entity'));
            }
            return;
        }

        if (!$entity->isNew()) {
            if ($entity->isAttributeChanged('supertypeEntityId')) {
                throw new BadRequest($this->getLanguage()->translate('supertypeCannotBeChanged', 'exceptions', 'Entity'));
            }

            foreach ($this->getMetadata()->get(['entityDefs', $this->entityName, 'fields']) as $field => $defs) {
                if (
                    in_array($field, self::SUBTYPE_EDITABLE_FIELDS, true)
                    || !empty($defs['notStorable'])
                    || !empty($defs['readOnly'])
                    || in_array($defs['type'] ?? null, ['link', 'linkMultiple'], true)
                ) {
                    continue;
                }

                if (!$entity->isAttributeChanged($field)) {
                    continue;
                }

                // the form sends empty values (e.g. [] instead of null) for parameters that are not used
                if (empty($entity->get($field)) && empty($entity->getFetched($field))) {
                    continue;
                }

                throw new BadRequest(sprintf(
                    $this->getLanguage()->translate('subtypeParamCannotBeChanged', 'exceptions', 'Entity'),
                    $this->getLanguage()->translate($field, 'fields', 'Entity')
                ));
            }

            return;
        }

        if (!empty($entity->get('primaryEntityId'))) {
            throw new BadRequest($this->getLanguage()->translate('derivativeFromSubtypeNotSupporting', 'exceptions', 'Entity'));
        }

        $supertype = $entity->get('supertypeEntityId');
        if (empty($supertype)) {
            throw new BadRequest($this->getLanguage()->translate('supertypeIsRequired', 'exceptions', 'Entity'));
        }

        $supertypeDefs = $this->getMetadata()->get(['scopes', $supertype]);
        if (empty($supertypeDefs) || !empty($supertypeDefs['emHidden'])) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('supertypeIsNotFound', 'exceptions', 'Entity'), $supertype));
        }

        if (($supertypeDefs['type'] ?? null) !== 'Base' || !empty($supertypeDefs['primaryEntityId'])) {
            throw new BadRequest($this->getLanguage()->translate('supertypeMustBeBase', 'exceptions', 'Entity'));
        }

        $prefix = $supertype . 'Type';
        if (!preg_match('/^' . preg_quote($prefix, '/') . '[A-Z][A-Za-z0-9]*$/', (string)$entity->get('code'))) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('subtypeCodeMustStartWithPrefix', 'exceptions', 'Entity'), $prefix));
        }

        $supertypeFields = $this->getMetadata()->get(['entityDefs', $supertype, 'fields'], []);

        // the "type" field is generated for the supertype together with its first subtype
        if (empty($this->getSubtypesIds($supertype)) && isset($supertypeFields['type'])) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('supertypeHasFieldType', 'exceptions', 'Entity'), $supertype));
        }

        foreach (self::SUBTYPE_RESERVED_FIELDS as $field) {
            if (isset($supertypeFields[$field])) {
                throw new BadRequest(sprintf($this->getLanguage()->translate('supertypeHasReservedField', 'exceptions', 'Entity'), $supertype, $field));
            }
        }

        // the records that already belong to other subtypes stay as they are, only the records without a subtype prevent it
        $recordsRepository = $this->getEntityManager()->getRepository($supertype);
        if (!empty($this->getSubtypesIds($supertype))) {
            $recordsRepository->where(['type' => null]);
        }

        if ($recordsRepository->count() > 0) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('supertypeHasRecords', 'exceptions', 'Entity'), $supertype));
        }

        if (empty($entity->get('iconClass'))) {
            $entity->set('iconClass', $this->getMetadata()->get(['clientDefs', $supertype, 'iconClass']));
        }
    }

    /**
     * The subtype table has no "deleted" column, so any row is an existing record.
     */
    protected function subtypeHasRecords(string $code): bool
    {
        $connection = $this->getEntityManager()->getDbal();

        $tableName = $this->getEntityManager()->getMapper()->toDb($code);
        if (!$connection->createSchemaManager()->tablesExist([$tableName])) {
            return false;
        }

        $id = $connection->createQueryBuilder()
            ->select('id')
            ->from($connection->quoteIdentifier($tableName))
            ->setMaxResults(1)
            ->fetchOne();

        return $id !== false;
    }

    public function getSubtypesIds(string $code): array
    {
        $res = [];
        foreach ($this->getMetadata()->get('scopes', []) as $scopeName => $scopeDefs) {
            if (($scopeDefs['type'] ?? null) === 'Subtype' && ($scopeDefs['supertypeId'] ?? null) === $code) {
                $res[] = $scopeName;
            }
        }

        return $res;
    }

    public function deleteEntity(OrmEntity $entity): bool
    {
        foreach ($this->getDerivativeEntitiesIds($entity->get('code')) as $derivativeEntityId) {
            $derivativeEntity = $this->get($derivativeEntityId);

            if (!empty($derivativeEntity)) {
                $this->deleteEntity($derivativeEntity);
            }
        }

        // delete relationships
        $saveMetadata = false;
        foreach ($entity->get('fields') ?? [] as $field) {
            if (in_array($field->get('type'), ['link', 'linkMultiple'])) {
                $this->getEntityManager()->getRepository('EntityField')->deleteFromMetadata($field);
                $saveMetadata = true;
            }
        }
        if ($saveMetadata) {
            $this->getMetadata()->save();
        }

        // delete translations
        $code = $entity->get('code');
        $labels = $this->getEntityManager()->getRepository('Translation')
            ->where([
                'OR' => [
                    [
                        'code*'  => "$code.%",
                        'module' => 'custom',
                    ],
                    [
                        'code' => [
                            "Global.scopeNames.$code",
                            "Global.scopeNamesPlural.$code",
                            "Global.scopeDescriptions.$code",
                            "Global.subtypeDescriptions.$code",
                        ],
                    ],
                ],
            ])
            ->find();
        foreach ($labels as $label) {
            $this->getEntityManager()->removeEntity($label);
        }

        // cascade remove Entity Matchings
        $this->getEntityManager()->getRepository('Matching')
            ->where(['entity' => $entity->id])
            ->removeCollection();

        // cascade remove the Consolidation record
        $consolidation = $this->getEntityManager()->getRepository('Consolidation')->getByEntityName($entity->get('code'));
        if (!empty($consolidation)) {
            $this->getEntityManager()->removeEntity($consolidation);
        }

        $this->getEntityManager()->getRepository('ClusterItem')->afterDeleteEntity($entity->get('code'));

        $pipelines = $this->getEntityManager()
            ->getRepository('DataPipeline')
            ->where(['sourceEntityId' => $entity->get('code')])
            ->find();
        foreach ($pipelines as $pipeline) {
            $this->getEntityManager()->removeEntity($pipeline);
        }

        // delete metadata
        foreach (['clientDefs', 'entityDefs', 'scopes'] as $type) {
            $fileName = "data/metadata/$type/{$entity->get('code')}.json";
            if (file_exists($fileName)) {
                unlink($fileName);
            }
        }

        $this->getDataManager()->clearCache();

        return true;
    }

    protected function afterSave(OrmEntity $entity, array $options = [])
    {
        if (empty($entity->get('primaryEntityId')) || $entity->get('role') == 'base') {
            if ($entity->isAttributeChanged('auditedDisabledFields')) {
                foreach ($entity->get('fields') ?? [] as $field) {
                    $changed = false;
                    if (in_array($field->get('code'), $entity->get('auditedDisabledFields'))) {
                        $field->set('auditableDisabled', true);
                        $changed = true;
                    } else if (!empty($field->get('auditableDisabled'))) {
                        $field->set('auditableDisabled', false);
                        $changed = true;
                    }

                    if ($changed) {
                        $this->getEntityManager()->getRepository('EntityField')->save($field);
                    }
                }
            }

            if ($entity->isAttributeChanged('auditedEnabledRelations')) {
                foreach ($entity->get('fields') ?? [] as $field) {
                    $changed = false;
                    if (in_array($field->get('code'), $entity->get('auditedEnabledRelations'))) {
                        $field->set('isAuditableRelation', true);
                        $changed = true;
                    } else if (!empty($field->get('isAuditableRelation'))) {
                        $field->set('isAuditableRelation', false);
                        $changed = true;
                    }

                    if ($changed) {
                        $this->getEntityManager()->getRepository('EntityField')->save($field);
                    }
                }
            }

            if ($entity->isAttributeChanged('nonDuplicatableFields')) {
                foreach ($entity->get('fields') ?? [] as $field) {
                    $changed = false;
                    if (in_array($field->get('code'), $entity->get('nonDuplicatableFields'))) {
                        $field->set('duplicateIgnore', true);
                        $changed = true;
                    } else if (!empty($field->get('duplicateIgnore'))) {
                        $field->set('duplicateIgnore', false);
                        $changed = true;
                    }

                    if ($changed) {
                        $this->getEntityManager()->getRepository('EntityField')->save($field);
                    }
                }
            }
        }

        if ($entity->isAttributeChanged('containsPersonalData') && !empty($entity->get('containsPersonalData'))) {
            $this->createErasureAction($entity);
        }

        parent::afterSave($entity, $options);
    }

    /**
     * The personal data of the records of the entity are erased by the action "Erasure": it is created when the entity
     * starts to contain personal data, unless the entity already has one.
     */
    protected function createErasureAction(OrmEntity $entity): void
    {
        $scope = $entity->get('code');

        $repository = $this->getEntityManager()->getRepository('ActionTypeErasure');
        if (!empty($repository->where(['targetEntity' => $scope])->findOne())) {
            return;
        }

        $action = $repository->get();
        $action->set([
            'name'                      => sprintf($this->getLanguage()->translate('erasureActionName', 'labels', 'Action'), $entity->get('name') ?? $scope),
            'isActive'                  => true,
            'targetEntity'              => $scope,
            'searchEntity'              => $scope,
            'sourceEntity'              => $scope,
            'usage'                     => 'record',
            'display'                   => 'dropdown',
            'massAction'                => true,
            'applyToPreselectedRecords' => true,
            'executeAs'                 => 'sameUser',
            'iconClass'                 => 'eraser',
        ]);

        $this->getEntityManager()->saveEntity($action);
    }

    protected function prepareVirtualFields(OrmEntity $entity): void
    {
        // prepare auditedDisabledFields
        $fields = [];
        $scope  = $entity->get('code') ?? $entity->get('name');
        foreach ($this->getMetadata()->get(['entityDefs', $scope, 'fields']) ?? [] as $field => $fieldDef) {
            if (!empty($fieldDef['auditableDisabled'])) {
                $fields[] = $field;
            }
        }
        $entity->set('auditedDisabledFields', $fields);

        $defaultRelationScopeAudited = [];
        foreach ($this->getMetadata()->get(['scopes']) as $scopeKey => $scopeDefs) {
            if (!empty($scopeDefs['defaultRelationAudited'])) {
                $defaultRelationScopeAudited[] = $scopeKey;
            }
        }

        //prepare auditedEnabledRelations
        $fields = [];
        foreach ($this->getMetadata()->get(['entityDefs', $scope, 'fields']) ?? [] as $field => $fieldDef) {
            if ($fieldDef['type'] !== 'linkMultiple') {
                continue;
            }

            if (!empty($fieldDef['isAuditableRelation'])) {
                $fields[] = $field;
                continue;
            }

            if (isset($fieldDef['isAuditableRelation'])) {
                continue;
            }

            $linkDefs = $this->getMetadata()->get(['entityDefs', $scope, 'links', $field]);
            if (empty($linkDefs['relationName']) || empty($linkDefs['entity']) || $this->getMetadata()->get(['scopes', ucfirst($linkDefs['relationName']), 'type']) !== 'Relation') {
                continue;
            }
            if (in_array($linkDefs['entity'], $defaultRelationScopeAudited)) {
                $fields[] = $field;
            }
        }
        $entity->set('auditedEnabledRelations', $fields);

        $fields = [];
        foreach ($this->getMetadata()->get(['entityDefs', $scope, 'fields']) ?? [] as $field => $defs) {
            if (!empty($defs['type']) && !empty($defs['duplicateIgnore'])) {
                $fields[] = $field;
            }
        }
        $entity->set('nonDuplicatableFields', $fields);
    }

    public function getDerivativeEntitiesIds(string $code): array
    {
        $res = [];
        foreach ($this->getMetadata()->get('scopes', []) as $scopeName => $scopeDefs) {
            if (!empty($scopeDefs['primaryEntityId']) && $scopeDefs['primaryEntityId'] === $code) {
                $res[] = $scopeName;
            }
        }

        return $res;
    }

    protected function getDataManager(): DataManager
    {
        return $this->container->get('dataManager');
    }

    protected function getTranslationRepository(): Translation
    {
        return $this->getEntityManager()->getRepository('Translation');
    }
}
