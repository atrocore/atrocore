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

use Atro\Core\ActiveLanguages\Resolver;
use Atro\Core\EventManager\Event;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Conflict;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Routing\RouteCompiler;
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

    public const SUBTYPE_RESERVED_FIELDS = ['supertype'];

    public const SUBTYPE_EDITABLE_FIELDS = ['name', 'namePlural', 'iconClass', 'description'];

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

    protected function prepareItem(string $code, ?array $row = null): ?array
    {
        if ($row === null) {
            $row = $this->getMetadata()->get("scopes.$code");
        }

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
        $onlyContributorDerivative = false;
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

            if (!empty($item['onlyContributorDerivative'])) {
                $onlyContributorDerivative = true;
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

            if ($onlyForDerivativeEnabled && ((empty($row['isCustom']) && empty($row['derivativeEnabled']) && !$this->isRelationOfDerivativeEnabledEntities($code, $row)) || !empty($row['primaryEntityId']) || ($row['type'] ?? null) === 'Subtype')) {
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

            if ($onlyContributorDerivative && (empty($row['primaryEntityId']) || ($row['role'] ?? null) !== 'contributor')) {
                continue;
            }

            if (!empty($item = $this->prepareItem($code, $row))) {
                $items[] = $item;
            }
        }

        return $items;
    }

    protected function isRelationOfDerivativeEnabledEntities(string $code, array $scopeDefs): bool
    {
        if (($scopeDefs['type'] ?? null) !== 'Relation' || !empty($scopeDefs['derivativeForRelation'])) {
            return false;
        }

        foreach ($this->getMetadata()->get(['entityDefs', $code, 'links'], []) as $linkDefs) {
            if (($linkDefs['type'] ?? null) !== 'belongsTo' || empty($linkDefs['entity'])) {
                continue;
            }

            $foreignScope = $this->getMetadata()->get(['scopes', $linkDefs['entity']], []);
            if (!empty($foreignScope['isCustom']) || !empty($foreignScope['derivativeEnabled'])) {
                return true;
            }
        }

        return false;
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

        $operationId = $this->container->get(RouteCompiler::class)->findOperationIdCollision($entity->get('code'));
        if ($operationId !== null) {
            throw new Conflict(sprintf(
                $this->getLanguage()->translate('operationIdCollision', 'exceptions', 'Entity'),
                $entity->get('code'),
                $operationId
            ));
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
            Util::createDir("data/metadata/{$type}");
            file_put_contents("data/metadata/$type/{$entity->get('code')}.json", $contents);
        }

        $entity->id = $entity->get('code');
        $entity->set('isCustom', true);
        $entity->set('customizable', true);

        // update metadata
        $this->updateScope($entity, [], true);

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

        $loadedData = $this->getMetadata()->loadData(true);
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

        $this->validateMultiParents($entity);

        $this->validateActiveLanguages($entity);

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

    protected function validateActiveLanguages(OrmEntity $entity): void
    {
        if (empty($entity->get('hasActiveLanguages'))) {
            $entity->set('activeLanguagesLink', null);
            return;
        }

        $path = (string)$entity->get('activeLanguagesLink');
        if ($path === '' || !$entity->isAttributeChanged('activeLanguagesLink')) {
            return;
        }

        if (!$this->container->get(Resolver::class)->isValidLinkPath($entity->get('code'), $path)) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('activeLanguagesLinkIsInvalid', 'exceptions', 'Entity'), $path));
        }
    }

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

    protected function validateMultiParents(OrmEntity $entity): void
    {
        if (
            $entity->isNew()
            || $entity->get('type') !== 'Hierarchy'
            || !$entity->isAttributeChanged('multiParents')
            || !empty($entity->getFetched('multiParents')) === !empty($entity->get('multiParents'))
        ) {
            return;
        }

        $codes = [(string)$entity->get('code')];
        foreach ($this->getMetadata()->get('scopes', []) as $scope => $scopeDefs) {
            if (($scopeDefs['primaryEntityId'] ?? null) === $entity->get('code')) {
                $codes[] = $scope;
            }
        }

        foreach ($codes as $code) {
            if ($this->getEntityManager()->getRepository($code)->hasRecordsWithParent()) {
                throw new BadRequest($this->getLanguage()->translate('multiParentsCannotBeChanged', 'exceptions', 'Entity'));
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

        if (empty($this->getSubtypesIds($supertype)) && isset($supertypeFields['type'])) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('supertypeHasFieldType', 'exceptions', 'Entity'), $supertype));
        }

        foreach (self::SUBTYPE_RESERVED_FIELDS as $field) {
            if (isset($supertypeFields[$field])) {
                throw new BadRequest(sprintf($this->getLanguage()->translate('supertypeHasReservedField', 'exceptions', 'Entity'), $supertype, $field));
            }
        }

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

        $this->getEntityManager()->getRepository('Matching')
            ->where(['entity' => $entity->id])
            ->removeCollection();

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
