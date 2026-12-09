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

namespace Atro\Core\Templates\Services;

use Atro\Core\AttributeFieldConverter;
use Atro\Core\EventManager\Event;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Conflict;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\Exceptions\NotModified;
use Atro\Core\Exceptions\NotUnique;
use Atro\Core\Templates\Entities\Hierarchy as HierarchyEntity;
use Atro\Core\Utils\Language;
use Atro\Core\Utils\Util;
use Espo\ORM\Entity;
use Espo\ORM\IEntity;
use Espo\ORM\EntityCollection;

class Hierarchy extends Base
{
    protected $mandatorySelectAttributeList = ['routes'];

    private array $parentsCache = [];

    protected function getForbiddenLinksToMerge(): array
    {
        $links = parent::getForbiddenLinksToMerge();
        if (empty($this->getMetadata()->get(['scopes', $this->entityName, 'multiParents']))) {
            $links[] = 'parents';
        }

        return $links;
    }

    protected function getFieldsNotCopiedFromPrimary(): array
    {
        return array_merge(parent::getFieldsNotCopiedFromPrimary(), ['parentId', 'parentIds', 'childrenIds', 'routes']);
    }

    public function getSelectAttributeList($params)
    {
        $res = parent::getSelectAttributeList($params);
        if (is_array($res) && $this->getMetadata()->get(['scopes', $this->getEntityType(), 'type']) == 'Hierarchy') {
            if (!in_array('sortOrder', $res)) {
                $res[] = 'sortOrder';
            }
        }

        return $res;
    }

    public function inheritAllForChildren(string $id): bool
    {
        if (!$this->getAcl()->check($this->entityType, 'edit')) {
            throw new Forbidden();
        }

        $parent = parent::getEntity($id);
        if (empty($parent)) {
            throw new NotFound();
        }

        $childrenIds = $this->getRepository()->getChildrenRecursivelyArray($id);
        if (empty($childrenIds)) {
            return false;
        }

        $children = $this->getRepository()->where(['id' => $childrenIds])->find();

        $inheritableFields = [];
        $inheritableLinks = [];
        foreach ($this->getRepository()->getInheritableFields() as $field) {
            if ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', $field, 'type']) === 'linkMultiple') {
                $inheritableLinks[] = $field;
            } else {
                $inheritableFields[] = $field;
            }
        }

        foreach ($children as $child) {
            $this->getServiceFactory()->create($child->getEntityType())->prepareEntityForOutput($child);
            $unInheritedFields = array_diff($inheritableFields, $this->getInheritedFromParentFields($parent, $child));
            foreach ($unInheritedFields as $unInheritedField) {
                if ($child->get($unInheritedField) === null) {
                    try {
                        $this->inheritField($unInheritedField, $child->get('id'));
                    } catch (\Throwable $e) {
                        $GLOBALS['log']->error('Inherit field failed: ' . $e->getMessage());
                    }
                }
            }

            foreach ($inheritableLinks as $link) {
                try {
                    $this->inheritAllForLink($child->get('id'), $link);
                } catch (\Throwable $e) {
                    $GLOBALS['log']->error('Inherit all for link failed: ' . $e->getMessage());
                }
            }

            $this->dispatchEvent('inheritAllForChild', new Event(['parent' => $parent, 'child' => $child]));
        }

        return true;
    }

    public function inheritAllFromParentViaJob(array $where): array
    {
        if (!$this->getAcl()->check($this->entityType, 'edit')) {
            throw new Forbidden();
        }

        $job = $this->getEntityManager()->getEntity('Job');
        $job->set([
            'name'    => $this->getLanguage()->translate('inheritAllFromParent', 'massActions'),
            'type'    => 'InheritAllFromParent',
            'payload' => [
                'entityType' => $this->entityType,
                'where'      => json_decode(json_encode($where), true),
            ],
        ]);

        $this->getEntityManager()->saveEntity($job);

        return ['jobId' => $job->get('id')];
    }

    public function inheritAllFromParent(string $id): bool
    {
        if (!$this->getAcl()->check($this->entityType, 'edit')) {
            throw new Forbidden();
        }

        return $this->inheritFromParent($id);
    }

    public function inheritFromParent(string $id): bool
    {
        $entity = $this->getRepository()->get($id);
        if (empty($entity)) {
            throw new NotFound();
        }

        $this->getAttributeFieldConverter()->putAttributesToEntity($entity);

        $parents = $entity->get('parents');
        if (empty($parents[0])) {
            return false;
        }

        $inheritableFields = [];
        $inheritableLinks = [];
        foreach ($this->getRepository()->getInheritableFields($entity->entityDefs['fields']) as $field) {
            if ($entity->entityDefs['fields'][$field]['type'] === 'linkMultiple') {
                $inheritableLinks[] = $field;
            } else {
                $inheritableFields[] = $field;
            }
        }

        foreach ($inheritableFields as $inheritableField) {
            if ($entity->get($inheritableField) == null) {
                try {
                    $this->inheritField($inheritableField, $entity->get('id'));
                } catch (\Throwable $e) {
                    $GLOBALS['log']->error('Inherit field failed: ' . $e->getMessage());
                }
            }
        }

        foreach ($inheritableLinks as $link) {
            try {
                $this->inheritAllForLink($entity->get('id'), $link);
            } catch (\Throwable $e) {
                $GLOBALS['log']->error('Inherit all for link failed: ' . $e->getMessage());
            }
        }

        $this->dispatchEvent('inheritAllFromParent', new Event(['parent' => $parents[0], 'child' => $entity]));

        return true;
    }

    public function fillFromChildrenViaJob(array $where): array
    {
        if (!$this->getAcl()->check($this->entityType, 'edit')) {
            throw new Forbidden();
        }

        $this->validateFillFromChildren();

        // no sync threshold: the records are always filled by the mass action jobs, which call fillFromChildren() for each
        $result = $this->executeMassAction([
            'action'             => 'fillFromChildren',
            'where'              => json_decode(json_encode($where), true),
            'maxCountWithoutJob' => 0,
            'maxChunkSize'       => $this->getConfig()->get('massUpdateMaxChunkSize', 3000),
            'minChunkSize'       => $this->getConfig()->get('massUpdateMinChunkSize', 400),
            'singleActionMethod' => 'fillFromChildren',
        ]);

        return ['jobId' => $result[3]->get('id')];
    }

    /**
     * Fills the empty fields, attributes and relations of a record with the values shared by all its direct children.
     * Existing values are never replaced. Returns false when the record has no children or nothing was filled.
     */
    public function fillFromChildren(string $id): bool
    {
        $this->validateFillFromChildren();

        $parent = $this->getRepository()->get($id);
        if (empty($parent)) {
            throw new NotFound();
        }

        if (!$this->getAcl()->check($parent, 'edit')) {
            throw new Forbidden();
        }

        $children = $parent->get('children');
        if (empty($children[0])) {
            return false;
        }

        $filled = false;

        // relations go first, so that a classification taken from the children brings its attributes to the parent
        if (!empty($this->getMetadata()->get(['scopes', $this->entityType, 'relationInheritance']))) {
            $filled = $this->fillRelationsFromChildren($parent, $children);
        }

        if (!empty($this->getMetadata()->get(['scopes', $this->entityType, 'fieldValueInheritance']))) {
            $filled = $this->fillFieldsFromChildren($id, $children) || $filled;
        }

        $this->dispatchEvent('afterFillFromChildren', new Event(['parent' => $parent, 'children' => $children, 'filled' => $filled]));

        return $filled;
    }

    protected function validateFillFromChildren(): void
    {
        if (!$this->isHierarchy()) {
            throw new BadRequest('Filling from children is available only for entities of type Hierarchy.');
        }

        if (!empty($this->getMetadata()->get(['scopes', $this->entityType, 'multiParents']))) {
            throw new BadRequest('Filling from children is not available when multiple parents are enabled.');
        }

        if (
            empty($this->getMetadata()->get(['scopes', $this->entityType, 'fieldValueInheritance']))
            && empty($this->getMetadata()->get(['scopes', $this->entityType, 'relationInheritance']))
        ) {
            throw new BadRequest('Filling from children requires field value inheritance or relation inheritance.');
        }
    }

    /**
     * A relation is filled when the parent has no record linked and all children are linked to the same records.
     * Additional fields of the relation are copied when all children have the same values for them.
     */
    protected function fillRelationsFromChildren(Entity $parent, EntityCollection $children): bool
    {
        $childrenIds = array_column($children->toArray(), 'id');
        $unInheritable = array_merge($this->getRepository()->getUnInheritableFields(), $this->getRepository()->getUnInheritableRelations());

        $filled = false;
        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $link => $fieldDefs) {
            if (($fieldDefs['type'] ?? null) !== 'linkMultiple' || !empty($fieldDefs['notStorable']) || in_array($link, $unInheritable)) {
                continue;
            }

            $relationName = $this->getMetadata()->get(['entityDefs', $this->entityType, 'links', $link, 'relationName']);
            if (empty($relationName)) {
                continue;
            }

            $relationEntityName = ucfirst($relationName);
            $relationRepository = $this->getEntityManager()->getRepository($relationEntityName);
            $keySet = $this->getRepository()->getMapper()->getKeys($parent, $link);

            if (!empty($relationRepository->select(['id'])->where([$keySet['nearKey'] => $parent->get('id')])->findOne())) {
                continue;
            }

            $additionalFields = $this->getAdditionalFieldsNames($this->entityType, $link);

            $linked = array_fill_keys($childrenIds, []);
            foreach ($relationRepository->where([$keySet['nearKey'] => $childrenIds])->find() as $relationRecord) {
                $foreignId = $relationRecord->get($keySet['distantKey']);
                if (empty($foreignId)) {
                    continue;
                }

                $additionalData = [];
                foreach ($additionalFields as $additionalField) {
                    $additionalData[$additionalField] = $relationRecord->get($additionalField);
                }
                $linked[$relationRecord->get($keySet['nearKey'])][$foreignId] = $additionalData;
            }

            $foreignIds = null;
            foreach ($linked as $childLinks) {
                $childForeignIds = array_keys($childLinks);
                sort($childForeignIds);
                if ($foreignIds !== null && $foreignIds !== $childForeignIds) {
                    continue 2;
                }
                $foreignIds = $childForeignIds;
            }

            if (empty($foreignIds)) {
                continue;
            }

            foreach ($foreignIds as $foreignId) {
                $input = new \stdClass();
                $input->{$keySet['nearKey']} = $parent->get('id');
                $input->{$keySet['distantKey']} = $foreignId;

                foreach ($additionalFields as $additionalField) {
                    $values = array_unique(array_map(fn($childLinks) => $this->normalizeValueForComparison($childLinks[$foreignId][$additionalField]), $linked));
                    if (count($values) === 1) {
                        $input->$additionalField = reset($linked)[$foreignId][$additionalField];
                    }
                }

                try {
                    $this->getServiceFactory()->create($relationEntityName)->createEntity($input);
                    $filled = true;
                } catch (NotUnique $e) {
                } catch (\Throwable $e) {
                    $GLOBALS['log']->error("Fill relation '$link' of {$this->entityType} '{$parent->get('id')}' from children failed: {$e->getMessage()}");
                }
            }
        }

        return $filled;
    }

    /**
     * Fills the empty fields and attribute values of the parent with the values shared by all children. An attribute that
     * is on every child is added to the parent, provided attributes can be linked to records and the user may add them.
     */
    protected function fillFieldsFromChildren(string $parentId, EntityCollection $children): bool
    {
        $converter = $this->getAttributeFieldConverter();

        // filling the relations can have added attributes to the parent
        $parent = $this->getRepository()->get($parentId);
        $parent->hasAllEntityAttributes = false;
        $converter->putAttributesToEntity($parent);
        foreach ($children as $child) {
            $converter->putAttributesToEntity($child);
        }

        $excludedAttributeIds = $this->getAttributeIdsExcludedFromFillFromChildren($parent);
        $parentAttributeIds = $this->getLinkedAttributeIds($parent);

        $childrenAttributeIds = [];
        $commonAttributeIds = null;
        foreach ($children as $child) {
            $childAttributeIds = $this->getLinkedAttributeIds($child);
            $childrenAttributeIds[$child->get('id')] = $childAttributeIds;
            $commonAttributeIds = $commonAttributeIds === null ? $childAttributeIds : array_values(array_intersect($commonAttributeIds, $childAttributeIds));
        }

        $attributeIdsToAdd = [];
        if (
            empty($this->getMetadata()->get(['scopes', $this->entityType, 'disableAttributeLinking']))
            && $this->getAcl()->check($parent, 'createAttributeValue')
        ) {
            $attributeIdsToAdd = array_values(array_diff($commonAttributeIds ?? [], $parentAttributeIds, $excludedAttributeIds));
        }

        // the fields of the parent and the fields of the attributes to add, which only the children have
        $fieldsDefs = $parent->entityDefs['fields'] ?? [];
        foreach ($children[0]->entityDefs['fields'] ?? [] as $field => $defs) {
            if (!isset($fieldsDefs[$field]) && in_array($defs['attributeId'] ?? null, $attributeIdsToAdd, true)) {
                $fieldsDefs[$field] = $defs;
            }
        }

        // values of the fields and of the attributes the parent already has, values of the attributes to add
        $inputs = [];
        $newAttributeInputs = [];
        foreach ($this->getRepository()->getInheritableFields($fieldsDefs) as $field) {
            $defs = $fieldsDefs[$field];
            $attributeId = $defs['attributeId'] ?? null;

            if (empty($defs['type']) || (!empty($defs['mainField']) && $defs['mainField'] !== $field)) {
                continue;
            }

            // system-managed fields such as the routes are never filled
            if (empty($attributeId) && (!empty($defs['readOnly']) || !empty($defs['protected']))) {
                continue;
            }

            // non-attribute linkMultiple fields are relations
            if ($defs['type'] === 'linkMultiple' && empty($attributeId)) {
                continue;
            }

            if (!empty($attributeId) && in_array($attributeId, $excludedAttributeIds, true)) {
                continue;
            }

            $relevantChildren = [];
            foreach ($children as $child) {
                if (empty($attributeId) || in_array($attributeId, $childrenAttributeIds[$child->get('id')], true)) {
                    $relevantChildren[] = $child;
                }
            }

            if (empty($relevantChildren)) {
                continue;
            }

            [$parts, $valueParts] = $this->getFieldPartsForFillFromChildren($relevantChildren[0], $field, $defs);

            $isNewAttribute = !empty($attributeId) && !in_array($attributeId, $parentAttributeIds, true);
            if (!$isNewAttribute && !$this->arePartsNull($parent, $valueParts)) {
                continue;
            }

            $sharedValue = null;
            foreach ($relevantChildren as $child) {
                $value = [];
                foreach ($parts as $part) {
                    $value[$part] = $child->get($part);
                }

                if ($sharedValue !== null && $this->normalizeValueForComparison($sharedValue) !== $this->normalizeValueForComparison($value)) {
                    continue 2;
                }
                $sharedValue = $value;
            }

            // all children are null, there is nothing to fill
            if ($this->arePartsNull($relevantChildren[0], $valueParts)) {
                continue;
            }

            if ($isNewAttribute) {
                $newAttributeInputs[$attributeId][$field] = (object)$sharedValue;
            } else {
                $inputs[$field] = (object)$sharedValue;
            }
        }

        if (empty($inputs) && empty($attributeIdsToAdd)) {
            return false;
        }

        $filled = $this->updateEntityInParts($parentId, $inputs);

        // an attribute is added together with its value, so that a required attribute is not added empty
        $attributeIdsWithoutValue = array_values(array_diff($attributeIdsToAdd, array_keys($newAttributeInputs)));
        if (!empty($newAttributeInputs)) {
            $input = $this->mergeInputs(array_merge(...array_values(array_map('array_values', $newAttributeInputs))));
            $input->__attributes = array_keys($newAttributeInputs);
            if ($this->updateEntityForFillFromChildren($parentId, $input)) {
                $filled = true;
            } else {
                foreach ($newAttributeInputs as $attributeId => $attributeInputs) {
                    $input = $this->mergeInputs($attributeInputs);
                    $input->__attributes = [$attributeId];
                    if ($this->updateEntityForFillFromChildren($parentId, $input)) {
                        $filled = true;
                    } else {
                        $attributeIdsWithoutValue[] = $attributeId;
                    }
                }
            }
        }

        // added last and on their own: the required check skips attributes that are only being added, but a required
        // attribute left empty would make every following update of the record fail
        if (!empty($attributeIdsWithoutValue)) {
            $filled = $this->updateEntityForFillFromChildren($parentId, (object)['__attributes' => $attributeIdsWithoutValue]) || $filled;
        }

        return $filled;
    }

    /**
     * Updates the record with all inputs at once, or with each input on its own if something prevents the update as a
     * whole (e.g. a field the user may not edit).
     */
    protected function updateEntityInParts(string $id, array $inputs): bool
    {
        if (empty($inputs)) {
            return false;
        }

        if ($this->updateEntityForFillFromChildren($id, $this->mergeInputs($inputs))) {
            return true;
        }

        $updated = false;
        foreach ($inputs as $input) {
            $updated = $this->updateEntityForFillFromChildren($id, $input) || $updated;
        }

        return $updated;
    }

    protected function mergeInputs(array $inputs): \stdClass
    {
        $result = new \stdClass();
        foreach ($inputs as $input) {
            foreach ($input as $key => $value) {
                $result->$key = $value;
            }
        }

        return $result;
    }

    protected function updateEntityForFillFromChildren(string $id, \stdClass $input): bool
    {
        // the update gets the same cached entity, its attributes must be loaded again to take the added ones
        $entity = $this->getRepository()->get($id);
        if (!empty($entity)) {
            $entity->hasAllEntityAttributes = false;
        }

        try {
            $this->updateEntity($id, $input);
        } catch (NotModified $e) {
        } catch (\Throwable $e) {
            $GLOBALS['log']->error("Fill {$this->entityType} '$id' from children failed: {$e->getMessage()}");

            return false;
        }

        return true;
    }

    /**
     * Returns the entity attributes that hold the value of a field (all of them are compared, so a value and its unit are
     * one value) and the ones that tell whether the field is empty.
     */
    protected function getFieldPartsForFillFromChildren(Entity $entity, string $field, array $defs): array
    {
        switch ($defs['type']) {
            case 'link':
            case 'file':
                $valueParts = [$field . 'Id'];
                break;
            case 'linkMultiple':
                $valueParts = [$field . 'Ids'];
                break;
            case 'rangeInt':
            case 'rangeFloat':
                $valueParts = [$field . 'From', $field . 'To'];
                break;
            default:
                $valueParts = [$field];
        }

        $parts = $valueParts;
        foreach (['UnitId', 'PrefixId'] as $suffix) {
            if ($entity->hasAttribute($field . $suffix)) {
                $parts[] = $field . $suffix;
            }
        }

        return [$parts, $valueParts];
    }

    /**
     * A blank value is not null, an empty list is.
     */
    protected function arePartsNull(Entity $entity, array $parts): bool
    {
        foreach ($parts as $part) {
            $value = $entity->get($part);
            if ($value !== null && $value !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Null and blank are different values. Lists of ids are compared regardless of their order.
     */
    protected function normalizeValueForComparison($value): string
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_array($item) && is_string($key) && str_ends_with($key, 'Ids')) {
                    sort($item);
                    $value[$key] = $item;
                }
            }
        }

        return json_encode($value);
    }

    protected function getLinkedAttributeIds(Entity $entity): array
    {
        $ids = [];
        foreach ($entity->entityDefs['fields'] ?? [] as $defs) {
            if (!empty($defs['attributeId']) && !empty($defs['attributeValueId'])) {
                $ids[$defs['attributeId']] = $defs['attributeId'];
            }
        }

        return array_values($ids);
    }

    /**
     * Attributes that are never added or filled on the parent by "Fill from children".
     */
    protected function getAttributeIdsExcludedFromFillFromChildren(Entity $parent): array
    {
        return [];
    }

    protected function getAllowedMassActions(): array
    {
        return array_merge(parent::getAllowedMassActions(), ['fillFromChildren']);
    }

    public function getTreeDataForSelectedNode(string $id, array $sortParams): array
    {
        $entity = $this->getEntity($id);

        if (empty($entity)) {
            throw new NotFound();
        }

        $treeBranches = [];
        $this->createTreeBranches($entity, $treeBranches);

        $tree = [];
        $this->prepareTreeForSelectedNode($treeBranches[0] ?? $entity, $tree, $sortParams);
        $this->prepareTreeData($tree);

        $total = empty($tree[0]['total']) ? 0 : $tree[0]['total'];

        return ['total' => $total, 'list' => $tree];
    }

    public function getTreeData(array $params): array
    {
        if (!$this->getAcl()->check($this->entityType, 'read')) {
            throw new Forbidden();
        }

        $sortBy = $params['sortBy'] ?? 'id';
        $order = !empty($params['asc']) ? 'ASC' : 'DESC';

        if (!isset($params['ids'])) {
            $params = $this->getParamsForTree($params['link'], $params['scope'], $params);
            $repository = $this->getRepository();
            $selectParams = $this->getSelectManager($this->entityType)->getSelectParams($params, true, true);
            $selectParams['distinct'] = true;
            $selectParams['select'] = ['id'];
            // the tree is sorted after building, while ordering of DISTINCT ids by a column outside the select fails on PostgreSQL
            unset($selectParams['orderBy'], $selectParams['order']);
            $collection = $repository->find($selectParams);

            $ids = array_column($collection->toArray(), 'id');
        } else {
            $ids = $params['ids'];
        }

        $tree = [];
        $treeBranches = [];

        foreach ($this->getRepository()->where(['id' => $ids])->select($this->getSelectForTree([$sortBy]))->find() as $entity) {
            $this->createTreeBranches($entity, $treeBranches, [$sortBy]);
        }

        if (!empty($treeBranches)) {
            foreach ($treeBranches as $entity) {
                $this->prepareTreeNode($entity, $tree, $ids, $sortBy);
            }
            $this->prepareTreeData($tree, $order);
        }

        return ['total' => count($ids), 'tree' => $tree];
    }

    protected function sortTreeData(array &$tree, string $order = 'ASC'): void
    {
        usort($tree, function ($a, $b) use ($order) {
            $cmp = ($a['sortValue'] ?? null) <=> ($b['sortValue'] ?? null);

            return $order === 'DESC' ? -$cmp : $cmp;
        });
    }

    protected function prepareTreeData(array &$tree, string $order = 'ASC'): void
    {
        $this->sortTreeData($tree, $order);

        $tree = array_values($tree);
        foreach ($tree as &$v) {
            if (!empty($v['children'])) {
                $this->prepareTreeData($v['children'], $order);
            }
            unset($v['sortValue']);
        }
    }

    protected function createTreeBranches(HierarchyEntity $entity, array &$treeBranches, array $additionalFields = []): void
    {
        $parentsIds = [];
        foreach ($entity->getRoutes() as $route) {
            $parentsIds[] = array_pop($route);
        }

        if (empty($parentsIds)) {
            $treeBranches[] = $entity;
        } else {
            $parents = [];
            $parentIdsToLoad = [];
            foreach ($parentsIds as $parentId) {
                if (!empty($this->parentsCache[$parentId])) {
                    $parents[] = clone $this->parentsCache[$parentId];
                    continue;
                }
                $parentIdsToLoad[] = $parentId;
            }

            if (!empty($parentIdsToLoad)) {
                $records = $this->getRepository()->where(['id' => $parentIdsToLoad])->select($this->getSelectForTree($additionalFields))->find();
                foreach ($records as $record) {
                    $parents[] = $record;
                    $this->parentsCache[$record->get('id')] = $record;
                }
            }

            if (empty($parents[0])) {
                $treeBranches[] = $entity;
            } else {
                foreach ($parents as $parent) {
                    $parent->child = $entity;
                    $this->createTreeBranches($parent, $treeBranches, $additionalFields);
                }
            }
        }
    }

    protected function prepareTreeNode($entity, array &$tree, array $ids, string $sortBy = 'id'): void
    {
        $value = $this->getNameFieldUtil()->getLocalizedValue($entity, $this->entityName);

        $tree[$entity->get('id')]['id'] = $entity->get('id');
        $tree[$entity->get('id')]['name'] = $value;
        $tree[$entity->get('id')]['scope'] = $this->entityName;
        $tree[$entity->get('id')]['disabled'] = !in_array($entity->get('id'), $ids);
        $tree[$entity->get('id')]['sortValue'] = $entity->get($sortBy);
        if (!empty($entity->child)) {
            if (empty($tree[$entity->get('id')]['children'])) {
                $tree[$entity->get('id')]['children'] = [];
            }
            $this->prepareTreeNode($entity->child, $tree[$entity->get('id')]['children'], $ids, $sortBy);
        }
    }

    protected function prepareTreeForSelectedNode($entity, array &$tree, array $sortParams, string $parentId = ''): void
    {
        $limit = $this->getConfig()->get('recordsPerPageSmall', 20);

        $position = $this->getRepository()->getEntityPosition($entity, $parentId, $sortParams);
        $index = $position === null ? 0 : $position - 1;

        $offset = $index - $limit;
        if ($offset < 0) {
            $offset = 0;
        }

        $children = $this->getChildren($parentId, array_merge($sortParams, ['offset' => $offset, 'maxSize' => $index - $offset + $limit]));
        if (!empty($children['list'])) {
            foreach ($children['list'] as $v) {
                $tree[$v['id']] = $v;
                $tree[$v['id']]['total'] = $children['total'];
                $tree[$v['id']]['disabled'] = false;
            }
        }

        if (!empty($entity->child)) {
            $tree[$entity->get('id')]['load_on_demand'] = false;
            if (empty($tree[$entity->get('id')]['children'])) {
                $tree[$entity->get('id')]['children'] = [];
            }
            $this->prepareTreeForSelectedNode($entity->child, $tree[$entity->get('id')]['children'], $sortParams, $entity->get('id'));
        }
    }

    public function inheritRelation(string $id, string $relationName, string $relationId): bool
    {
        if (!$this->getAcl()->check($this->entityType, 'edit')) {
            throw new Forbidden();
        }

        $entity = $this->getRepository()->get($id);
        if (empty($entity)) {
            throw new NotFound();
        }

        $metaRelationName = $this->getMetadata()->get(['entityDefs', $this->entityType, 'links', $relationName, 'relationName']);
        if (empty($metaRelationName)) {
            throw new BadRequest("Relation '$relationName' not found on entity '$this->entityType'.");
        }

        $relationEntityName = ucfirst($metaRelationName);
        $relationRepository = $this->getEntityManager()->getRepository($relationEntityName);
        $keySet             = $relationRepository->getMapper()->getKeys($entity, $relationName);

        $relationRecord = $relationRepository
            ->where([
                $keySet['nearKey']    => $id,
                $keySet['distantKey'] => $relationId,
            ])
            ->findOne();

        if (empty($relationRecord)) {
            throw new NotFound();
        }

        $additionalFields = $relationRepository->getAdditionalFieldsNames();
        if (empty($additionalFields)) {
            return true;
        }

        $parentsIds = $entity->getLinkMultipleIdList('parents');
        if (empty($parentsIds)) {
            return true;
        }

        $parentRelationRecord = $relationRepository
            ->where([
                $keySet['nearKey']    => $parentsIds,
                $keySet['distantKey'] => $relationId,
            ])
            ->findOne();

        if (empty($parentRelationRecord)) {
            return true;
        }

        $input = new \stdClass();
        foreach ($additionalFields as $field) {
            $input->{$field} = $parentRelationRecord->get($field);
        }

        return $this->getServiceFactory()->create($relationEntityName)->updateEntity($relationRecord->get('id'), $input);
    }

    public function notInheritRelation(string $id, string $relationName, string $relationId): bool
    {
        if (!$this->getAcl()->check($this->entityType, 'edit')) {
            throw new Forbidden();
        }

        if (empty($this->getMetadata()->get(['entityDefs', $this->entityType, 'links', $relationName, 'relationName']))) {
            throw new BadRequest("Relation '$relationName' not found on entity '$this->entityType'.");
        }

        return $this->unlinkEntity($id, $relationName, $relationId);
    }

    public function inheritAllForLink(string $id, string $link): bool
    {
        if (!$this->getAcl()->check($this->entityType, 'edit')) {
            throw new Forbidden();
        }

        $event = $this->dispatchEvent('beforeInheritAllForLink', new Event(['id' => $id, 'link' => $link]));

        $id = $event->getArgument('id');
        $link = $event->getArgument('link');

        if (empty($id) || empty($link)) {
            throw new BadRequest("'id' and 'link' is required parameters.");
        }

        $entity = $this->getRepository()->get($id);
        if (empty($entity)) {
            throw new NotFound();
        }

        if ($this->getMetadata()->get(['scopes', $entity->getEntityType(), 'type']) !== 'Hierarchy') {
            throw new BadRequest("Inheriting available only for entities type Hierarchy.");
        }

        if (!$this->getMetadata()->get(['scopes', $entity->getEntityType(), 'relationInheritance'])) {
            throw new BadRequest("Relations inheriting is disabled.");
        }

        $relationName = $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'links', $link, 'relationName']);
        if (empty($relationName)) {
            return false;
        }

        $relationEntityName = ucfirst($relationName);

        if (in_array($link, $this->getRepository()->getUnInheritableFields())) {
            return false;
        }

        $parentsIds = $entity->getLinkMultipleIdList('parents');
        if (empty($parentsIds[0])) {
            return false;
        }

        $keySet = $this->getRepository()->getMapper()->getKeys($entity, $link);

        $parentsCollection = $this->getEntityManager()->getRepository($relationEntityName)
            ->where([$keySet['nearKey'] => $parentsIds])
            ->find();

        if (!empty($parentsCollection[0])) {
            $additionalFields = $this->getAdditionalFieldsNames($entity->getEntityType(), $link);
            $maxMassLinkCount = $this->getConfig()->get('maxMassLinkCount', 20);
            foreach ($parentsCollection as $k => $parentItem) {
                if (empty($parentItem->get($keySet['distantKey']))) {
                    continue;
                }

                $input = new \stdClass();
                $input->{$keySet['nearKey']} = $id;
                $input->{$keySet['distantKey']} = $parentItem->get($keySet['distantKey']);
                foreach ($additionalFields as $additionalField) {
                    $input->{$additionalField} = $parentItem->get($additionalField);
                }
                if ($k < $maxMassLinkCount) {
                    try {
                        $this->getServiceFactory()->create($relationEntityName)->createEntity($input);
                    } catch (NotUnique $e) {
                    } catch (Forbidden $e) {
                    }
                } else {
                    $this->getPendingEntityActionManager()->pushCreateEntity($relationEntityName, $input);
                }
            }
        }

        return $this->dispatchEvent('afterInheritAllForLink', new Event(['entity' => $entity, 'link' => $link, 'result' => true]))->getArgument('result');
    }

    public function inheritField(string $field, string $id): bool
    {
        $event = $this->dispatchEvent('beforeInheritField', new Event(['id' => $id, 'field' => $field]));

        $id = $event->getArgument('id');
        $field = $event->getArgument('field');

        if (in_array($field, $this->getRepository()->getUnInheritedFields())) {
            return false;
        }

        $entity = $this->getRepository()->get($id);

        if (empty($entity)) {
            throw new NotFound();
        }

        if (!$this->getAcl()->check($entity, 'edit')) {
            throw new Forbidden();
        }

        $this->getAttributeFieldConverter()->putAttributesToEntity($entity);

        // an attribute with the disabled inheritance keeps its own value
        if (!empty($entity->entityDefs['fields'][$field]['inheritanceDisabled'])) {
            return false;
        }

        $parents = $entity->get('parents');
        if (empty($parents[0])) {
            throw new BadRequest('No parents found.');
        }

        $resultInput = new \stdClass();
        foreach ($parents as $parent) {
            $this->getAttributeFieldConverter()->putAttributesToEntity($parent);
            $input = new \stdClass();

            $fieldDefs = $parent->entityDefs['fields'][$field] ?? $this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', $field]);
            if (empty($fieldDefs['type'])) {
                continue;
            }
            switch ($fieldDefs['type']) {
                case 'file':
                case 'link':
                    $input->{$field . 'Id'} = $parent->get($field . 'Id');
                    $input->{$field . 'Name'} = $parent->get($field . 'Name');
                    break;
                case 'multiEnum':
                case 'enum':
                    $field = $this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', $field, 'multilangField'], $field);
                    $input->$field = $parent->get($field);
                    break;
                case 'rangeInt':
                case 'rangeFloat':
                    $input->{$field . 'From'} = $parent->get($field . 'From');
                    $input->{$field . 'To'} = $parent->get($field . 'To');
                    if (!empty($fieldDefs['measureId'])) {
                        $input->{$field . 'UnitId'} = $parent->get($field . 'UnitId');
                    }
                    break;
                case 'linkMultiple':
                    if (!empty($fieldDefs['attributeId'])) {
                        $input->{$field . 'Ids'} = $parent->get($field . 'Ids');
                    } else {
                        $input->{$field . 'Ids'} = array_column($parent->get($field)->toArray(), 'id');
                    }
                    break;
                case 'int':
                case 'float':
                case 'varchar':
                    if (empty($fieldDefs['combinedField'])) {
                        $input->$field = $parent->get($field);
                    } else {
                        $mainField = $fieldDefs['mainField'];
                        $input->$mainField = $parent->get($mainField);
                        $input->{$mainField . 'UnitId'} = $parent->get($mainField . 'UnitId');
                    }
                    break;
                default:
                    $input->$field = $parent->get($field);
                    break;
            }

            foreach ($input as $k => $v) {
                if (property_exists($resultInput, $k) && $resultInput->$k !== $v) {
                    throw new BadRequest($this->getLanguage()->translate('parentRecordsHaveDifferentValues', 'exceptions'));
                }
            }

            $resultInput = clone $input;
        }

        try {
            $this->updateEntity($id, $resultInput);
        } catch (Conflict $e) {
        } catch (NotModified $e) {
        }

        return true;
    }

    public function getChildren(string $parentId, array $params): array
    {
        $result = [];
        $params = $this->getParamsForTree($params['link'] ?? '', $params['scope'] ?? '', $params);

        $records = $this->getRepository()->getChildrenArray($parentId, true, $params);
        if (empty($records)) {
            return [
                'list'  => [],
                'total' => 0
            ];
        }

        $offset = $params['offset'];
        $total = $this->getRepository()->getChildrenCount($parentId, $params);
        $ids = [];
        foreach ($this->getRepository()->where(['id' => array_column($records, 'id')])->find() as $entity) {
            if ($this->getAcl()->check($entity, 'read')) {
                $ids[] = $entity->get('id');
            }
        }

        foreach ($records as $k => $record) {
            $value = $this->getNameFieldUtil()->getLocalizedValue($record, $this->entityName);
            $result[] = [
                'id'             => $record['id'],
                'name'           => $value,
                'offset'         => $offset + $k,
                'total'          => $total,
                'disabled'       => !in_array($record['id'], $ids),
                'load_on_demand' => !empty($record['childrenCount']) && $record['childrenCount'] > 0,
                'scope'          => $this->entityName,
            ];
        }

        return [
            'list'  => $result,
            'total' => $total
        ];
    }

    public function getEntity(string $id, ?string $withRelationships = null): ?IEntity
    {
        $entity = parent::getEntity($id, $withRelationships);

        if ($this->isHierarchy()) {
            if (!empty($entity)) {
                $entity->set('inheritedFields', $this->getInheritedFields($entity));
            }
        }

        return $entity;
    }

    public function createEntity(\stdClass $attachment): string
    {
        if (!$this->isHierarchy()) {
            return parent::createEntity($attachment);
        }

        $this->prepareChildInputData($attachment);

        if (property_exists($attachment, 'routesNames')) {
            unset($attachment->routesNames);
        }

        $id = parent::createEntity($attachment);
        $entity = $this->getRepository()->get($id);

        // run inherit all for child relations
        if (!empty($entity) && !empty($this->getMetadata()->get(['scopes', $entity->getEntityType(), 'relationInheritance']))) {
            foreach ($this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'links']) as $link => $linkDefs) {
                $relationName = $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'links', $link, 'relationName']);
                if (!empty($relationName) && !in_array($link, $this->getRepository()->getUnInheritableFields())) {
                    $parentsIds = $entity->getLinkMultipleIdList('parents');
                    if (!empty($parentsIds[0])) {
                        $this->unlinkAll($entity->get('id'), $link);
                        $this->inheritAllForLink($entity->get('id'), $link);
                    }
                }
            }
        }

        // inherit all attribute values from parents
        if ($this->getMetadata()->get("scopes.{$entity->getEntityName()}.hasAttribute")) {
            /** @var \Atro\Repositories\Attribute $attributeRepo */
            $attributeRepo = $this->getEntityManager()->getRepository('Attribute');
            $attributeRepo->inheritAllAttributeValuesFromParents($entity);
        }

        return $id;
    }

    public function prepareChildInputData(\stdClass $attachment): void
    {
        if (property_exists($attachment, 'parentsIds') && !empty($attachment->parentsIds[0])) {
            $duplicatingEntityId = $attachment->_duplicatingEntityId ?? null;

            $nonInheritedKeys = array_merge(
                $this->getNonInheritedFieldsKeys(),
                $this->getInheritanceDisabledAttributesKeys((string)$attachment->parentsIds[0])
            );

            foreach ($this->getDuplicateAttributes($attachment->parentsIds[0]) as $field => $value) {
                if (property_exists($attachment, $field) || in_array($field, $nonInheritedKeys)) {
                    continue 1;
                }
                $attachment->$field = $value;
            }
            if (empty($this->getMetadata()->get(['scopes', $this->entityType, 'relationInheritance'])) && property_exists($attachment, '_duplicatingEntityId')) {
                unset($attachment->_duplicatingEntityId);

                // the child inherits from its parents instead of duplicating the record, but still gets its attributes
                if (!empty($duplicatingEntityId)) {
                    $attachment->__duplicatingEntityId = $duplicatingEntityId;
                }
            }
        }
    }

    public function updateEntity(string $id, \stdClass $data): bool
    {
        if (!$this->isHierarchy()) {
            return parent::updateEntity($id, $data);
        }

        if (property_exists($data, '_position') && property_exists($data, '_target') && property_exists($data, 'parentId')) {
            if (empty($entity = $this->getRepository()->get($id))) {
                throw new NotFound();
            }
            if (!$this->getAcl()->check($entity, 'edit')) {
                throw new Forbidden();
            }

            $this->validateArchivedRecordUpdate($entity, $data);
            if ($this->hasArchivedRecords($this->entityType, [$data->parentId, $this->getRepository()->getParentRecord((string)$id)['id'] ?? null])) {
                throw new BadRequest($this->container->get('language')->translate('archivedRecordCannotBeLinked', 'exceptions', 'Global'));
            }

            $sortAsc = true;
            if (property_exists($data, '_sortAsc')) {
                $sortAsc = $data->_sortAsc === true;
            }
            $this->getRepository()->updatePositionInTree((string)$id, (string)$data->_position, (string)$data->_target, (string)$data->parentId, $sortAsc);
            return true;
        }

        if (property_exists($data, '_fieldValueInheritance') && $data->_fieldValueInheritance) {
            return parent::updateEntity($id, $data);
        }

        if (empty($this->getMetadata()->get(['scopes', $this->entityType, 'fieldValueInheritance']))) {
            return parent::updateEntity($id, $data);
        }

        // the values compared with the children are the values after the pending steps of the record
        $this->runPendingEntityActions((string)$id);

        $fetchedEntity = $this->getRepository()->get($id);

        if (!empty($fetchedEntity)) {
            $hasChildren = $this->getRepository()->hasChildren($id);
            if ($hasChildren){
                $this->getAttributeFieldConverter()->putAttributesToEntity($fetchedEntity);

                $fetchedEntity->hasAllEntityAttributes = false;
                $entityData = Util::arrayKeysToUnderScore($fetchedEntity->toArray());
            }
        }

        parent::updateEntity($id, $data);

        if (!empty($hasChildren)){
            $this->getRepository()->pushLinkMultipleFields($entityData);
            $this->pushInheritedValues($entityData, clone $data);
        }

        return true;
    }

    public function linkEntity($id, $link, $foreignId)
    {
        if (!$this->isHierarchy()) {
            return parent:: linkEntity($id, $link, $foreignId);
        }
        /**
         * Delegate to Update if ManyToOne or OneToOne relation
         */
        if ($this->getMetadata()->get(['entityDefs', $this->entityName, 'links', $link, 'type']) === 'belongsTo') {
            $data = new \stdClass();
            $data->{"{$link}Id"} = $foreignId;
            try {
                $this->updateEntity($id, $data);
            } catch (NotModified $e) {
                // ignore
            }

            return true;
        }

        /**
         * Delegate to Update if OneToMany relation
         */
        if (!empty($linkData = $this->getOneToManyRelationData($link))) {
            $this->handleLinkOneToManyRelation($id, $link, $foreignId, $linkData);
            return true;
        }

        if (empty($this->getMetadata()->get(['scopes', $this->entityType, 'relationInheritance']))) {
            return parent::linkEntity($id, $link, $foreignId);
        }

        if ($this->isPendingEntityAction()) {
            return parent::linkEntity($id, $link, $foreignId);
        }

        $result = parent::linkEntity($id, $link, $foreignId);
        $this->pushInheritedLinks($id, $link, $foreignId);

        $foreignEntity = $this->getMetadata()->get(['entityDefs', $this->entityName, 'links', $link, 'entity']);
        $foreignLink = $this->getMetadata()->get(['entityDefs', $this->entityName, 'links', $link, 'foreign']);

        if (!empty($foreignEntity) && !empty($foreignLink)) {
            $service = $this->getServiceFactory()
                ->create($foreignEntity);
            if (method_exists($service, 'pushInheritedLinks')) {
                $service->pushInheritedLinks($foreignId, $foreignLink, $id);
            }
        }

        return $result;
    }

    public function unlinkEntity($id, $link, $foreignId)
    {
        if (!$this->isHierarchy()) {
            return parent::unlinkEntity($id, $link, $foreignId);
        }

        /**
         * Delegate to Update if ManyToOne or OneToOne relation
         */
        if ($this->getMetadata()->get(['entityDefs', $this->entityName, 'links', $link, 'type']) === 'belongsTo') {
            $data = new \stdClass();
            $data->{"{$link}Id"} = null;
            try {
                $this->updateEntity($id, $data);
            } catch (NotModified $e) {
                // ignore
            }

            return true;
        }

        /**
         * Delegate to Update if OneToMany relation
         */
        if (!empty($linkData = $this->getOneToManyRelationData($link))) {
            $data = new \stdClass();
            $data->{"{$linkData['foreign']}Id"} = null;
            try {
                $this->getServiceFactory()->create($linkData['entity'])->updateEntity($foreignId, $data);
            } catch (NotModified $e) {
                // ignore
            }

            return true;
        }

        if (empty($this->getMetadata()->get(['scopes', $this->entityType, 'relationInheritance']))) {
            return parent::unlinkEntity($id, $link, $foreignId);
        }

        if ($this->isPendingEntityAction()) {
            return parent::unlinkEntity($id, $link, $foreignId);
        }

        $result = parent::unlinkEntity($id, $link, $foreignId);
        $this->pushInheritedUnlinks($id, $link, $foreignId);

        return $result;
    }

    public function deleteEntity(string $id): bool
    {
        if (!$this->isHierarchy()) {
            return parent::deleteEntity($id);
        }

        $childrenIds = $this->getRepository()->getChildrenRecursivelyArray($id);
        while (!empty($childrenIds)) {
            parent::deleteEntity(array_pop($childrenIds));
        }

        return parent::deleteEntity($id);
    }

    public function prepareCollectionForOutput(EntityCollection $collection, array $selectParams = []): void
    {
        parent::prepareCollectionForOutput($collection, $selectParams);

        if ($this->isHierarchy()) {
            $this->prepareHasChildren($collection);
            $this->prepareRoutesNames($collection, $selectParams);
        }
    }

    public function prepareEntityForOutput(Entity $entity)
    {
        parent::prepareEntityForOutput($entity);

        if ($this->isHierarchy()) {
            $entity->set('isRoot', empty($this->getRepository()->getRoutes($entity)));

            if ($entity->get('hasChildren') === null) {
                $this->prepareHasChildren(new EntityCollection([$entity], $entity->getEntityName()));
            }

            if ($entity->get('routesNames') === null) {
                $this->prepareRoutesNames(new EntityCollection([$entity], $entity->getEntityName()));
            }

            if (empty($this->getMetadata()->get(['scopes', $entity->getEntityName(), 'multiParents']))) {
                $routesNames = $entity->get('routesNames');
                if ($routesNames !== null) {
                    $route = $routesNames[0] ?? [];
                    $parent = array_pop($route);

                    $entity->set('parentId', $parent['id'] ?? null);
                    $entity->set('parentName', $parent['name'] ?? null);
                }
            }
        }
    }

    public function prepareRoutesNames(EntityCollection $collection, array $selectParams = []): void
    {
        if (empty($collection[0]) || !$this->isRoutesNamesRequested($selectParams)) {
            return;
        }

        $routesItemsIds = [];
        foreach ($collection as $entity) {
            foreach ($entity->getRoutes() as $ids) {
                $routesItemsIds = array_merge($routesItemsIds, $ids);
            }
        }

        $routeEntities = [];
        foreach ($this->getRepository()->where(['id' => $routesItemsIds])->find() as $item) {
            $routeEntities[$item->get('id')] = $item;
        }

        $name = Language::getLocalizedFieldName($this->container, $collection->getEntityName(), 'name');

        foreach ($collection as $entity) {
            $routesNames = [];
            $routesNamesSimplified = [];
            foreach ($entity->getRoutes() as $k => $ids) {
                foreach ($ids as $id) {
                    $itemName = !empty($routeEntities[$id]) ? ($routeEntities[$id]->get($name) ?? $routeEntities[$id]->get('name')) : $id;

                    $routesNames[$k][] = [
                        'id'   => $id,
                        'name' => $itemName,
                    ];
                    $routesNamesSimplified[$k][] = $itemName;
                }
            }
            $entity->set('routesNames', $routesNames);
            $entity->set('routesNamesSimplified', array_map(fn($names) => '|' . implode('|', $names) . '|', $routesNamesSimplified));
        }
    }

    protected function isRoutesNamesRequested(array $selectParams): bool
    {
        if (!empty(array_intersect(['routes', 'routesNamesSimplified'], $selectParams['select'] ?? []))) {
            return true;
        }

        if (empty($this->getMemoryStorage()->get('exportJobId'))) {
            return true;
        }

        foreach ($this->getMemoryStorage()->get('exportConfiguration') ?? [] as $item) {
            if (in_array($item['field'] ?? null, ['routes', 'routesNamesSimplified']) && ($item['entity'] ?? null) === $this->entityType) {
                return true;
            }
        }

        return false;
    }

    public function prepareHasChildren(EntityCollection $collection): void
    {
        if (!empty($this->getMemoryStorage()->get('exportJobId'))) {
            return;
        }

        if (empty($collection[0])) {
            return;
        }

        $data = $this->getRepository()->hasChildrenByIds(array_column($collection->toArray(), 'id'));

        foreach ($collection as $entity) {
            $entity->set('hasChildren', $data[$entity->get('id')]);
        }
    }

    protected function handleInput(\stdClass $data, ?string $id = null): void
    {
        if (empty($this->getMetadata()->get(['scopes', $this->entityType, 'multiParents']))) {
            if (property_exists($data, 'parentId') && empty($data->parentsIds)) {
                if (empty($data->parentId)) {
                    $data->parentsIds = [];
                    $data->parentsNames = new \stdClass();
                } else {
                    $data->parentsIds = [$data->parentId];
                    if (property_exists($data, 'parentName')) {
                        $data->parentsNames = json_decode(json_encode([$data->parentId => $data->parentName]));
                    }
                }
            }
        }

        parent::handleInput($data, $id);
    }

    public function findLinkedEntities($id, $link, $params)
    {
        $result = parent::findLinkedEntities($id, $link, $params);

        $this->markInheritedRecords($result, $id, $link);

        return $result;
    }

    public function markInheritedRecords(array &$result, string $id, string $link): void
    {
        if (!empty($this->getMemoryStorage()->get('exportJobId'))) {
            return;
        }

        if ($this->getMetadata()->get(['scopes', $this->entityType, 'type']) !== 'Hierarchy') {
            return;
        }

        if (empty($this->getMetadata()->get(['scopes', $this->entityType, 'relationInheritance']))) {
            return;
        }

        if (in_array($link, $this->getRepository()->getUnInheritableFields())) {
            return;
        }

        if (empty($result['collection'][0])) {
            return;
        }

        $entity = $this->getRepository()->get($id);
        if (empty($entity)) {
            return;
        }

        $relationName = $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'links', $link, 'relationName']);
        if (empty($relationName)) {
            return;
        }

        $parentsIds = $entity->getLinkMultipleIdList('parents');
        if (empty($parentsIds)) {
            return;
        }

        $relationEntityName = ucfirst($relationName);
        $ids = array_column($result['collection']->toArray(), 'id');
        $keySet = $this->getRepository()->getMapper()->getKeys($entity, $link);

        $parentsCollection = $this->getEntityManager()->getRepository($relationEntityName)
            ->where([
                $keySet['nearKey']    => $parentsIds,
                $keySet['distantKey'] => $ids
            ])
            ->find();

        $parentsDistantIds = array_column($parentsCollection->toArray(), $keySet['distantKey']);

        $itemCollection = $this->getEntityManager()->getRepository($relationEntityName)
            ->where([
                $keySet['nearKey']    => $entity->get('id'),
                $keySet['distantKey'] => $ids
            ])
            ->find();

        $additionalFields = $this->getAdditionalFieldsNames($entity->getEntityType(), $link);

        $skipIds = [];
        foreach ($itemCollection as $item) {
            if (!in_array($item->get($keySet['distantKey']), $parentsDistantIds)) {
                $skipIds[] = $item->get($keySet['distantKey']);
                continue;
            }

            foreach ($parentsCollection as $parentItem) {
                if ($parentItem->get($keySet['distantKey']) !== $item->get($keySet['distantKey'])) {
                    continue;
                }
                foreach ($additionalFields as $additionalFieldName) {
                    if ($item->get($additionalFieldName) !== $parentItem->get($additionalFieldName)) {
                        $skipIds[] = $item->get($keySet['distantKey']);
                        break;
                    }
                }
            }
        }

        foreach ($result['collection'] as $item) {
            $item->isInherited = !in_array($item->get('id'), $skipIds);
        }
    }

    protected function getAdditionalFieldsNames(string $entityType, string $link): array
    {
        $relationName = $this->getMetadata()->get(['entityDefs', $entityType, 'links', $link, 'relationName']);

        return $this
            ->getEntityManager()
            ->getRepository(ucfirst($relationName))
            ->getAdditionalFieldsNames();
    }

    protected function duplicateParents($entity, $duplicatingEntity): void
    {
        $defs = $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'links', 'parents'], []);

        if (!array_key_exists('relationName', $defs) || empty($defs['relationName'])) {
            return;
        }

        $relationEntityName = ucfirst($defs['relationName']);

        $children = $this->getEntityManager()->getRepository($relationEntityName)->where([
            'entityId' => $duplicatingEntity->get('id')
        ])->find();

        if (count($children) > 0) {
            $service = $this->container->get('serviceFactory')->create($relationEntityName);

            foreach ($children->toArray() as $child) {
                $data = $service->getDuplicateAttributes($child['id']);
                $data->entityId = $entity->get('id');

                $service->createEntity($data);
            }
        }
    }

    protected function duplicateChildren($entity, $duplicatingEntity): void
    {
        // ignore duplicating for link 'children'
    }

    public function pushInheritedValues(array $parent, \stdClass $data, ?string $parentStepId = null): void
    {
        $children = $this->getRepository()->getChildrenArray($parent['id']);
        foreach ($children as $childArray) {
            $child = $this->getRepository()->get();
            $child->set($childArray);
            $this->getAttributeFieldConverter()->putAttributesToEntity($child);
            $childData = Util::arrayKeysToUnderScore($child->toArray());
            $this->getRepository()->pushLinkMultipleFields($childData);
            $inputData = $this->createInputDataForInheritedValues($child, $parent, $childData, clone $data);
            if (!empty((array)$inputData)) {
                $inputData->_fieldValueInheritance = true;
                $stepId = $this->getPendingEntityActionManager()->pushUpdateEntity($this->entityType, $childData['id'], $inputData, $parentStepId);
                if ($childArray['childrenCount'] > 0) {
                    $this->pushInheritedValues($childData, clone $inputData, $stepId);
                }
            }
        }
    }

    public function pushInheritedLinks(string $id, string $link, string $foreignId, ?string $parentStepId = null): void
    {
        if ($this->getMetadata()->get(['scopes', $this->entityType, 'type']) !== 'Hierarchy') {
            return;
        }

        if (empty($this->getMetadata()->get(['scopes', $this->entityType, 'relationInheritance']))) {
            return;
        }

        if (in_array($link, $this->getRepository()->getUnInheritableFields())) {
            return;
        }

        if (empty($this->getMetadata()->get(['entityDefs', $this->entityType, 'links', $link, 'relationName']))) {
            return;
        }

        $children = $this->getRepository()->getChildrenArray($id);
        foreach ($children as $child) {
            $stepId = $this->getPendingEntityActionManager()->pushLinkEntity($this->entityType, $child['id'], $link, $foreignId, $parentStepId);
            if ($child['childrenCount'] > 0) {
                $this->pushInheritedLinks($child['id'], $link, $foreignId, $stepId);
            }
        }
    }

    public function pushInheritedUnlinks(string $id, string $link, string $foreignId, ?string $parentStepId = null): void
    {
        if (in_array($link, $this->getRepository()->getUnInheritableFields())) {
            return;
        }

        if (empty($this->getMetadata()->get(['entityDefs', $this->entityType, 'links', $link, 'relationName']))) {
            return;
        }

        $children = $this->getRepository()->getChildrenArray($id);
        foreach ($children as $child) {
            $stepId = $this->getPendingEntityActionManager()->pushUnlinkEntity($this->entityType, $child['id'], $link, $foreignId, $parentStepId);
            if ($child['childrenCount'] > 0) {
                $this->pushInheritedUnlinks($child['id'], $link, $foreignId, $stepId);
            }
        }
    }

    protected function createInputDataForInheritedValues(Entity $entity, array $parent, array $child, \stdClass $data): \stdClass
    {
        $unInheritedFields = [];
        foreach ($this->getRepository()->getUnInheritedFields() as $field) {
            $list = $this->getFieldManagerUtil()->getActualAttributeList($this->entityName, $field, $entity);

            $unInheritedFields = array_merge($unInheritedFields, $list);
            $unInheritedFields[] = $field;
        }

        // the attributes with the disabled inheritance are defined on the entity, not in the metadata
        foreach ($entity->entityDefs['fields'] ?? [] as $field => $defs) {
            if (!empty($defs['inheritanceDisabled'])) {
                $unInheritedFields = array_merge($unInheritedFields, $this->getFieldManagerUtil()->getActualAttributeList($this->entityName, $field, $entity));
                $unInheritedFields[] = $field;
            }
        }

        $inputData = new \stdClass();
        foreach ($data as $field => $value) {
            if (in_array($field, $unInheritedFields)) {
                continue 1;
            }
            $underScoredField = Util::toUnderScore($field);
            if (!array_key_exists($underScoredField, $parent)) {
                continue 1;
            }

            $parentValue = $parent[$underScoredField];
            $childValue = $child[$underScoredField] ?? null;

            if ($this->areValuesEqual($entity, $field, $parentValue, $childValue)) {
                $inputData->$field = $value;
            }
        }

        return $inputData;
    }

    protected function getInheritedFromParentFields(Entity $parent, Entity $child): array
    {
        $inheritedFields = [];
        foreach ($this->getRepository()->getInheritableFields($child->entityDefs['fields'] ?? null) as $field) {
            $fieldDefs = $child->entityDefs['fields'][$field] ?? $this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', $field]);
            if (empty($fieldDefs['type'])) {
                continue;
            }
            switch ($fieldDefs['type']) {
                case 'file':
                case 'link':
                    if ($this->areValuesEqual($parent, $field . 'Id', $parent->get($field . 'Id'), $child->get($field . 'Id'))) {
                        $inheritedFields[] = $field;
                    }
                    break;
                case 'linkMultiple':
                    if (!empty($fieldDefs['noLoad'])) {
                        break;
                    }

                    if (!in_array($field, $this->getRepository()->getUnInheritedFields())) {
                        if (!empty($fieldDefs['attributeId'])) {
                            $parentIds = $parent->get($field . 'Ids') ?? [];
                            $entityIds = $child->get($field . 'Ids') ?? [];
                        } else {
                            $parentIds = $parent->getLinkMultipleIdList($field);
                            $entityIds = $child->getLinkMultipleIdList($field);
                        }

                        sort($parentIds);
                        sort($entityIds);
                        if ($this->areValuesEqual($parent, $field . 'Ids', $parentIds, $entityIds)) {
                            $inheritedFields[] = $field;
                        }
                    }
                    break;
                default:
                    if ($this->areValuesEqual($parent, $field, $parent->get($field), $child->get($field))) {
                        $inheritedFields[] = $field;
                    }
                    break;
            }
        }

        return $inheritedFields;
    }

    protected function getInheritedFields(Entity $entity): array
    {
        // exit if children link does not exist
        if (!$this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'links', 'children'])) {
            return [];
        }

        if (empty($this->getMetadata()->get(['scopes', $entity->getEntityType(), 'fieldValueInheritance']))) {
            return [];
        }

        $parents = $this->getRepository()
            ->join('children')
            ->where(['children.id' => $entity->get('id')])
            ->find();

        if (empty($parents[0])) {
            return [];
        }

        $inheritedFields = [];
        foreach ($parents as $parent) {
            $this->getServiceFactory()->create($parent->getEntityType())->prepareEntityForOutput($parent);
            $this->getAttributeFieldConverter()->putAttributesToEntity($parent);
            $inheritedFields = array_merge($inheritedFields, $this->getInheritedFromParentFields($parent, $entity));
        }

        return $inheritedFields;
    }

    /**
     * The keys of the attributes with the disabled inheritance, a new child record does not get their values.
     */
    protected function getInheritanceDisabledAttributesKeys(string $parentId): array
    {
        if (!$this->getMetadata()->get(['scopes', $this->entityType, 'hasAttribute'])) {
            return [];
        }

        $parent = $this->getRepository()->get($parentId);
        if (empty($parent)) {
            return [];
        }

        $this->getAttributeFieldConverter()->putAttributesToEntity($parent);

        $fieldsDefs = $parent->entityDefs['fields'] ?? [];

        $disabled = [];
        foreach ($fieldsDefs as $field => $defs) {
            if (!empty($defs['attributeId']) && !empty($defs['inheritanceDisabled'])) {
                $disabled[] = $field;
            }
        }

        // the parts of such an attribute, e.g. the unit or the range limits, are not inherited as well
        foreach ($fieldsDefs as $field => $defs) {
            if (!empty($defs['attributeId']) && in_array($defs['mainField'] ?? $defs['multilangField'] ?? null, $disabled, true)) {
                $disabled[] = $field;
            }
        }

        // the keys of a field: the field itself or its Id/Name (link) and Ids/Names (linkMultiple)
        $result = [];
        foreach ($disabled as $field) {
            $result = array_merge(
                $result,
                $this->getFieldManagerUtil()->getActualAttributeList($this->entityName, $field, $parent),
                $this->getFieldManagerUtil()->getNotActualAttributeList($this->entityName, $field, $parent)
            );
        }

        return $result;
    }

    protected function getNonInheritedFieldsKeys(): array
    {
        $result = [];

        $unInheritedFields = $this->getRepository()->getUnInheritedFields();

        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $field => $fieldData) {
            if (!in_array($field, $unInheritedFields)) {
                continue 1;
            }

            if ($fieldData['type'] === 'linkMultiple' || !empty($fieldData['notStorable'])) {
                continue 1;
            }

            if ($fieldData['type'] === 'link') {
                $result[] = $field . 'Id';
                $result[] = $field . 'Name';
            } else {
                $result[] = $field;
            }
        }

        return $result;

    }

    public function isHierarchy(): bool
    {
        return $this->getMetadata()->get(['scopes', $this->entityType, 'type']) === 'Hierarchy';
    }

    public function getSelectForTree(array $additionalFields = []): array
    {
        $res = ['id', $this->getNameFieldUtil()->getField($this->entityType), 'routes'];
        $field = $this->getNameFieldUtil()->getLocalizedField($this->entityType);
        if (!empty($field)) {
            $res[] = $field;
        }
        if (!empty($additionalFields)) {
            foreach ($additionalFields as $additionalField) {
                if (!in_array($additionalField, $res)) {
                    $res[] = $additionalField;
                }
            }
        }

        return $res;
    }

    protected function getAttributeFieldConverter(): AttributeFieldConverter
    {
        return $this->container->get(AttributeFieldConverter::class);
    }

    protected function getLanguage(): Language
    {
        return $this->container->get('language');
    }
}
