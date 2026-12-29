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

namespace Atro\Core\Templates\Repositories;

use Atro\Core\Container;
use Atro\Core\Exceptions\BadRequest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Atro\Core\Utils\Util;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;

class Hierarchy extends Base
{
    protected string $tableName;
    protected string $hierarchyTableName;

    public function __construct(string $entityType, Container $container)
    {
        parent::__construct($entityType, $container);

        $this->tableName = $this->getEntityManager()->getMapper()->toDb($this->entityType);
        $this->hierarchyTableName = $this->tableName . '_hierarchy';
    }

    public function isMultiParents(): bool
    {
        return !empty($this->getMetadata()->get(['scopes', $this->entityType, 'multiParents']));
    }

    public function getParentsIds(Entity $entity): array
    {
        if ($this->isMultiParents()) {
            return $entity->getLinkMultipleIdList('parents');
        }

        if ($entity->has('parentId')) {
            return empty($entity->get('parentId')) ? [] : [$entity->get('parentId')];
        }

        return $this->getEntitiesParents([$entity->get('id')])[$entity->get('id')] ?? [];
    }

    public function getParents(Entity $entity): EntityCollection
    {
        $parentsIds = $this->getParentsIds($entity);
        if (empty($parentsIds)) {
            return new EntityCollection([], $this->entityType);
        }

        return $this->where(['id' => $parentsIds])->find();
    }

    public function hasRecordsWithParent(): bool
    {
        if ($this->isMultiParents()) {
            $id = $this->getConnection()->createQueryBuilder()
                ->select('entity_id')
                ->from($this->hierarchyTableName)
                ->where('deleted = :false')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->setMaxResults(1)
                ->fetchOne();
        } else {
            $id = $this->getConnection()->createQueryBuilder()
                ->select('id')
                ->from($this->tableName)
                ->where('parent_id IS NOT NULL')
                ->andWhere('deleted = :false')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->setMaxResults(1)
                ->fetchOne();
        }

        return !empty($id);
    }

    public function getRoutes(Entity $entity): array
    {
        $res = $entity->get('routes');
        if ($res === null) {
            $dbData = $this->getConnection()->createQueryBuilder()
                ->select('routes')
                ->from($this->tableName)
                ->where('id=:id')
                ->setParameter('id', $entity->get('id'))
                ->fetchAssociative();

            if (!empty($dbData) && $dbData['routes'] !== null) {
                $res = json_decode($dbData['routes'], true);
            } else {
                $res = $this->buildRoutes($entity->get('id'));
            }

            $entity->set('routes', $res);
        }

        $routes = [];
        foreach ($res as $route) {
            $part = explode("|", $route);
            array_pop($part);
            array_shift($part);
            $routes[] = $part;
        }

        return $routes;
    }

    /**
     * Build routes for entity and all its children.
     *
     * @param string $id
     * @return array
     */
    public function buildRoutes(string $id): array
    {
        $routes = $this->saveRoutes($id, $this->prepareRoutes($id));

        foreach ($this->getChildrenIds($id) as $childId) {
            if ($this->isMultiParents()) {
                $this->buildRoutes($childId);
            } else {
                $this->buildChildRoutes($childId, $id, $routes);
            }
        }

        return $routes;
    }

    protected function buildChildRoutes(string $id, string $parentId, array $parentRoutes): void
    {
        $routes = [];
        foreach (empty($parentRoutes) ? [''] : $parentRoutes as $route) {
            $routes[] = substr($route, 0, -1) . "|$parentId|";
        }

        $routes = $this->saveRoutes($id, $routes);

        foreach ($this->getChildrenIds($id) as $childId) {
            $this->buildChildRoutes($childId, $id, $routes);
        }
    }

    protected function saveRoutes(string $id, array $routes): array
    {
        if ($routes === ['']) {
            $routes = [];
        }

        $this->getConnection()->createQueryBuilder()
            ->update($this->tableName)
            ->set('routes', ':routes')
            ->where('id = :id')
            ->setParameter('routes', json_encode($routes))
            ->setParameter('id', $id)
            ->executeQuery();

        return $routes;
    }

    protected function getChildrenIds(string $id): array
    {
        if ($this->isMultiParents()) {
            return $this->getConnection()->createQueryBuilder()
                ->select('entity_id')
                ->from($this->hierarchyTableName)
                ->where('parent_id = :id')
                ->setParameter('id', $id)
                ->fetchFirstColumn();
        }

        return $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from($this->tableName)
            ->where('parent_id = :id')
            ->setParameter('id', $id)
            ->fetchFirstColumn();
    }

    protected function getParentRows(string $id): array
    {
        if ($this->isMultiParents()) {
            return $this->getConnection()->createQueryBuilder()
                ->select('t.id, t.deleted')
                ->from($this->hierarchyTableName, 'h')
                ->innerJoin('h', $this->tableName, 't', 't.id = h.parent_id')
                ->where('h.entity_id = :id')
                ->andWhere('h.deleted = :false')
                ->setParameter('id', $id)
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        }

        return $this->getConnection()->createQueryBuilder()
            ->select('p.id, p.deleted')
            ->from($this->tableName, 't')
            ->innerJoin('t', $this->tableName, 'p', 'p.id = t.parent_id')
            ->where('t.id = :id')
            ->setParameter('id', $id)
            ->fetchAllAssociative();
    }

    public function findRelated(Entity $entity, $relationName, array $params = [])
    {
        if ($relationName === 'children') {
            $params['orderBy'] = $this->isMultiParents() ? $this->hierarchyTableName . '_mm.hierarchy_sort_order' : 'sortOrder';
            $params['order'] = "ASC";
        }

        return parent::findRelated($entity, $relationName, $params);
    }

    protected function beforeRestore($id)
    {
        parent::beforeRestore($id);

        $res = $this->getParentRows((string)$id)[0] ?? [];

        if (empty($res) && !$this->isMultiParents()) {
            $this->getConnection()->createQueryBuilder()
                ->update($this->tableName)
                ->set('parent_id', ':null')
                ->where('id = :id')
                ->setParameter('null', null, ParameterType::NULL)
                ->setParameter('id', (string)$id)
                ->executeStatement();
        }

        if (!empty($res['id']) && !empty($res['deleted'])) {
            if ($this->isMultiParents()) {
                throw new BadRequest('Restore prohibited for entity with possible multiple parents.');
            }
            $this->container->get('serviceFactory')->create($this->entityType)->restoreEntity($res['id']);
        }
    }

    protected function afterRestore($entity)
    {
        parent::afterRestore($entity);

        $this->buildRoutes($entity->id);
    }

    protected function getTreeSortColumn(string $sortBy): string
    {
        $fieldDefs = $this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', $sortBy]);
        if ($sortBy !== 'id' && (empty($fieldDefs) || !empty($fieldDefs['notStorable']))) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('filterContainsUnknownField', 'exceptions', 'Global'), $sortBy));
        }

        return Util::toUnderScore($sortBy);
    }

    public function getEntityPosition(Entity $entity, string $parentId, array $sortParams): ?int
    {
        $quotedTableName = $this->getConnection()->quoteIdentifier($this->tableName);
        $quotedHierarchyTableName = $this->getConnection()->quoteIdentifier($this->hierarchyTableName);

        if (!empty($sortParams) && !empty($sortParams['sortBy'])) {
            $primarySortBy = $this->getTreeSortColumn($sortParams['sortBy']);
            $sortOrder = !empty($sortParams['asc']) ? 'ASC' : 'DESC';
        } else {
            $primarySortBy = 'sort_order';
            $sortOrder = (!empty($this->getMetadata()->get(['entityDefs', $this->entityType, 'collection', 'asc'])) ? 'ASC' : 'DESC');
        }

        $secondarySortBy = $this->getMetadata()->get(['entityDefs', $this->entityType, 'collection', 'sortBy']);
        $secondarySortBy = Util::toUnderScore(!empty($secondarySortBy) ? $secondarySortBy : 'name');

        if (empty($parentId)) {
            $rootCondition = $this->isMultiParents() ? 't.routes= :emptyRoutes' : 't.parent_id IS NULL';
            $query = "SELECT x.position
                      FROM (SELECT t.id, ROW_NUMBER() OVER (ORDER BY t.$primarySortBy $sortOrder, t.$secondarySortBy $sortOrder, t.id ASC) AS position
                            FROM $quotedTableName t
                            WHERE t.deleted=:deleted AND $rootCondition) x
                      WHERE x.id= :id";
        } elseif (!$this->isMultiParents()) {
            $query = "SELECT x.position
                      FROM (SELECT t.id, ROW_NUMBER() OVER (ORDER BY t.$primarySortBy $sortOrder, t.$secondarySortBy $sortOrder, t.id ASC) AS position
                            FROM $quotedTableName t
                            WHERE t.parent_id=:parentId AND t.deleted=:deleted) x
                      WHERE x.id=:id";
        } else {
            $primarySortBy = $primarySortBy === 'sort_order' ? 'h.hierarchy_sort_order' : 't.' . $primarySortBy;
            $query = "SELECT x.position
                      FROM (SELECT t.id, ROW_NUMBER() OVER (ORDER BY $primarySortBy $sortOrder, t.$secondarySortBy $sortOrder, t.id ASC) AS position
                            FROM $quotedHierarchyTableName h
                                LEFT JOIN $quotedTableName t ON t.id=h.entity_id
                                LEFT JOIN $quotedTableName t1 ON t1.id=h.parent_id
                            WHERE h.parent_id=:parentId AND h.deleted=:deleted AND t.deleted=:deleted AND t1.deleted=:deleted) x
                      WHERE x.id=:id";
        }

        $sth = $this->getEntityManager()->getPDO()->prepare($query);
        $sth->bindValue(':id', $entity->get('id'), \PDO::PARAM_STR);
        $sth->bindValue(':deleted', false, \PDO::PARAM_BOOL);

        if (!empty($parentId)) {
            $sth->bindValue(':parentId', $parentId, \PDO::PARAM_STR);
        } elseif ($this->isMultiParents()) {
            $sth->bindValue(':emptyRoutes', '[]', \PDO::PARAM_STR);
        }

        $sth->execute();

        $position = $sth->fetch(\PDO::FETCH_COLUMN);

        return empty($position) ? null : (int)$position;
    }

    public function clearDeletedRecords(): void
    {
        if (empty($this->seed)) {
            return;
        }

        parent::clearDeletedRecords();

        if (!$this->isMultiParents()) {
            $this->clearMissingParents();
            return;
        }

        $tableName = $this->getEntityManager()->getMapper()->toDb($this->entityName);

        foreach (['entity_id', 'parent_id'] as $column) {
            while (true) {
                $ids = $this->getConnection()->createQueryBuilder()
                    ->select('h.id')
                    ->from("{$tableName}_hierarchy", 'h')
                    ->leftJoin('h', $tableName, 't', "t.id=h.$column")
                    ->where("t.id IS NULL")
                    ->setFirstResult(0)
                    ->setMaxResults(10000)
                    ->fetchFirstColumn();

                if (empty($ids)) {
                    break;
                }

                $this->getConnection()->createQueryBuilder()
                    ->delete("{$tableName}_hierarchy")
                    ->where('id IN (:ids)')
                    ->setParameter('ids', $ids, $this->getConnection()::PARAM_STR_ARRAY)
                    ->executeQuery();
            }
        }
    }

    public function deleteFromDb(string $id): bool
    {
        $result = parent::deleteFromDb($id);

        if (!$this->isMultiParents()) {
            $this->getConnection()->createQueryBuilder()
                ->update($this->tableName)
                ->set('parent_id', ':null')
                ->where('parent_id = :id')
                ->setParameter('null', null, ParameterType::NULL)
                ->setParameter('id', $id)
                ->executeStatement();
        }

        return $result;
    }

    protected function clearMissingParents(): void
    {
        while (true) {
            $ids = $this->getConnection()->createQueryBuilder()
                ->select('t.id')
                ->from($this->tableName, 't')
                ->leftJoin('t', $this->tableName, 'p', 'p.id = t.parent_id')
                ->where('t.parent_id IS NOT NULL')
                ->andWhere('p.id IS NULL')
                ->setMaxResults(10000)
                ->fetchFirstColumn();

            if (empty($ids)) {
                break;
            }

            $this->getConnection()->createQueryBuilder()
                ->update($this->tableName)
                ->set('parent_id', ':null')
                ->where('id IN (:ids)')
                ->setParameter('null', null, ParameterType::NULL)
                ->setParameter('ids', $ids, $this->getConnection()::PARAM_STR_ARRAY)
                ->executeStatement();
        }
    }

    public function getInheritableFields(?array $fieldsDefs = null): array
    {
        $unInheritableFields = $this->getUnInheritableFields();

        $fields = [];

        $fieldsDefs = $fieldsDefs ?? $this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []);

        foreach ($fieldsDefs as $field => $fieldData) {
            if (in_array($field, $fields) || in_array($field, $unInheritableFields)) {
                continue;
            }

            if (!empty($fieldData['notStorable']) || !empty($fieldData['inheritanceDisabled'])) {
                continue;
            }

            $mainField = $fieldData['mainField'] ?? $fieldData['multilangField'] ?? null;
            if (!empty($mainField) && !empty($fieldsDefs[$mainField]['inheritanceDisabled'])) {
                continue;
            }

            $fields[] = $field;
        }

        return $fields;
    }

    public function getUnInheritableFields(): array
    {
        $fields = array_merge($this->getMetadata()->get('app.nonInheritedFields', []), $this->getMetadata()->get(['scopes', $this->entityType, 'mandatoryUnInheritedFields'], []));
        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $field => $defs) {
            if (!empty($defs['inheritanceDisabled'])) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    public function getUnInheritableRelations(): array
    {
        $result = array_merge([], $this->getMetadata()->get('app.nonInheritedFields', []));
        $result = array_merge($result, $this->getMetadata()->get(['scopes', $this->entityType, 'mandatoryUnInheritedFields'], []));
        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $field => $defs) {
            if ($defs['type'] == 'linkMultiple' && !empty($defs['isUninheritableRelation'])) {
                $result[] = $field;
            }
        }

        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'links'], []) as $link => $linkDefs) {
            if (!empty($linkDefs['type']) && $linkDefs['type'] === 'hasMany') {
                if (empty($linkDefs['relationName'])) {
                    $result[] = $link;
                }
            }
        }

        return $result;
    }

    /**
     * @deprecated use getUnInheritableFields instead
     */
    public function getUnInheritedFields(): array
    {
        return $this->getUnInheritableFields();
    }

    /**
     * @deprecated use getUnInheritableRelations instead
     */
    public function getUnInheritedRelations(): array
    {
        return $this->getUnInheritableRelations();
    }

    public function pushLinkMultipleFields(array &$result): void
    {
        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields']) as $field => $fieldData) {
            if (
                array_key_exists('type', $fieldData)
                && $fieldData['type'] === 'linkMultiple'
                && array_key_exists('noLoad', $fieldData)
                && $fieldData['noLoad'] === false
                && !in_array($field, $this->getUnInheritedFields())
            ) {
                if (empty($entity)) {
                    $entity = $this->get($result['id']);
                }
                $result["{$field}_ids"] = $entity->getLinkMultipleIdList($field);
                sort($result["{$field}_ids"]);
            }
        }
    }

    public function updatePositionInTree(string $entityId, string $position, string $target, string $parentId, bool $sortAsc = true): void
    {
        $relationRepository = null;
        if ($this->isMultiParents()) {
            /** @var Relation $relationRepository */
            $relationRepository = $this->getEntityManager()->getRepository(ucfirst(Util::toCamelCase($this->hierarchyTableName)));

            $entity = $relationRepository->where(['entityId' => $entityId])->findOne();

            if (!empty($parentId)) {
                if (empty($entity)) {
                    $entity = $relationRepository->get();
                    $entity->set('entityId', $entityId);
                }
                $entity->set('parentId', $parentId);
                $this->getEntityManager()->saveEntity($entity);
            } elseif (!empty($entity)) {
                $this->getEntityManager()->removeEntity($entity, ['move' => true]);
            }
        } else {
            $entity = $this->get($entityId);
            if (!empty($entity) && $entity->get('parentId') !== ($parentId === '' ? null : $parentId)) {
                $entity->set('parentId', $parentId === '' ? null : $parentId);
                $this->getEntityManager()->saveEntity($entity);
            }
        }

        $ids = array_column($this->getChildrenArray($parentId, false), 'id');
        unset($ids[array_search($entityId, $ids)]);
        $ids = array_values($ids);

        $sortedIds = [];
        if ($position === 'after') {
            foreach ($ids as $id) {
                if ($sortAsc) {
                    $sortedIds[] = $id;
                    if ($id === $target) {
                        $sortedIds[] = $entityId;
                    }
                } else {
                    if ($id === $target) {
                        $sortedIds[] = $entityId;
                    }
                    $sortedIds[] = $id;
                }
            }
        } elseif ($position === 'inside') {
            if ($sortAsc) {
                $sortedIds = array_merge([$entityId], $ids);
            } else {
                $sortedIds = array_merge($ids, [$entityId]);
            }
        }

        $collection = [];
        if (empty($relationRepository) || empty($parentId)) {
            $field = 'sortOrder';
            foreach ($this->where(['id' => $sortedIds])->find() as $v) {
                $collection[$v->get('id')] = $v;
            }
        } else {
            $field = 'hierarchySortOrder';
            foreach ($relationRepository->where(['entityId' => $sortedIds])->find() as $v) {
                $collection[$v->get('entityId')] = $v;
            }
        }

        foreach ($sortedIds as $k => $id) {
            $sortOrder = $k * 10;
            $entity = $collection[$id];
            $entity->set($field, $sortOrder);
            $this->getEntityManager()->saveEntity($entity);
        }
    }

    public function getParentsRecursivelyArray(string $id): array
    {
        $entity = $this->get($id);

        if (empty($entity)) {
            return [];
        }

        $res = [];
        foreach ($this->getRoutes($entity) as $ids) {
            $res = array_merge($res, $ids);
        }

        return $res;
    }

    public function getChildrenRecursivelyArray(string $id): array
    {
        $result = [];
        $parentsIds = [$id];

        while (!empty($parentsIds)) {
            $qb = $this->getDbal()->createQueryBuilder();
            if ($this->isMultiParents()) {
                $qb->select('DISTINCT h.entity_id')
                    ->from($this->hierarchyTableName, 'h')
                    ->innerJoin('h', $this->tableName, 't', 't.id = h.entity_id AND t.deleted = :false')
                    ->where('h.parent_id IN (:parentsIds)')
                    ->andWhere('h.deleted = :false');
            } else {
                $qb->select('id')
                    ->from($this->tableName)
                    ->where('parent_id IN (:parentsIds)')
                    ->andWhere('deleted = :false');
            }

            $childrenIds = $qb
                ->setParameter('parentsIds', $parentsIds, Connection::PARAM_STR_ARRAY)
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchFirstColumn();

            $parentsIds = array_values(array_diff($childrenIds, $result, [$id]));
            $result = array_merge($result, $parentsIds);
        }

        return $result;
    }

    public function getLeafChildren(string $id): array
    {
        $children = $this->getChildrenRecursivelyArray($id);

        return array_values(array_diff($children, array_keys(array_filter($this->hasChildrenByIds($children)))));
    }

    public function getChildrenArray(string $parentId, bool $withChildrenCount = true, array $params = []): array
    {
        $countParams = json_decode(json_encode($params), true);
        $mapper = $this->getMapper();

        $params['where'][] = $this->getChildrenWhere($parentId);

        $mtAlias = $this->getMapper()->getQueryConverter()->getMainTableAlias();
        $sp = $this->convertToSelectParams($params);
        $qb = $mapper->createSelectQueryBuilder($this->get(), $sp);

        $qb->select("$mtAlias.*");

        if (!empty($parentId) && !$this->isMultiParents()) {
            $primarySortBy = !empty($sp['orderBy']) ? $this->getTreeSortColumn($sp['orderBy']) : 'sort_order';
            $sortOrder = $sp['order'] ?? (!empty($this->getMetadata()->get(['entityDefs', $this->entityType, 'collection', 'asc'])) ? 'ASC' : 'DESC');
            $secondarySortBy = $this->getMetadata()->get(['entityDefs', $this->entityType, 'collection', 'sortBy']);
            $secondarySortBy = Util::toUnderScore(!empty($secondarySortBy) ? $secondarySortBy : 'name');

            $qb->orderBy("$mtAlias.$primarySortBy", $sortOrder)->addOrderBy("$mtAlias.$secondarySortBy", $sortOrder);
        } elseif (!empty($parentId)) {
            if (!empty($sp['orderBy'])) {
                $primarySortBy = $this->getTreeSortColumn($sp['orderBy']);
            } else {
                $primarySortBy = 'sort_order';
            }

            $secondarySortBy = $this->getMetadata()->get(['entityDefs', $this->entityType, 'collection', 'sortBy']);
            $secondarySortBy = Util::toUnderScore(!empty($secondarySortBy) ? $secondarySortBy : 'name');
            $quotedHierarchyTableName = $this->getConnection()->quoteIdentifier($this->hierarchyTableName);

            $sortOrder = $sp['order'] ?? (!empty($this->getMetadata()->get(['entityDefs', $this->entityType, 'collection', 'asc'])) ? 'ASC' : 'DESC');
            $withDeleted = !empty($sp['withDeleted']) && $sp['withDeleted'] === true;

            $qb->addSelect('h.hierarchy_sort_order');
            $qb->leftJoin($mtAlias, $quotedHierarchyTableName, 'h', "h.entity_id = $mtAlias.id")
                ->andWhere('h.parent_id = :parentId')
                ->orderBy($primarySortBy === 'sort_order' ? 'h.hierarchy_sort_order' : "$mtAlias.$primarySortBy", $sortOrder)
                ->addOrderBy($secondarySortBy === 'sort_order' ? 'h.hierarchy_sort_order' : "$mtAlias.$secondarySortBy", $sortOrder)
                ->setParameter('parentId', $parentId);

            if (!$withDeleted) {
                $qb->andWhere('h.deleted = :deleted');
                $qb->setParameter('deleted', false, ParameterType::BOOLEAN);
            }
        }

        if ($withChildrenCount) {
            $sp = $this->convertToSelectParams($countParams);
            $sp['aggregation'] = 'COUNT';
            $sp['aggregationBy'] = 'id';
            $sp['skipBelongsToJoins'] = true;
            $selectCountQuery = $mapper->createSelectQueryBuilder($this->get(), $sp, true);
            if ($this->isMultiParents()) {
                $selectCountQuery->andWhere("{$mtAlias}.routes LIKE CONCAT('%|', mt_alias.id, '|\"%')");
            } else {
                $selectCountQuery->andWhere("{$mtAlias}.parent_id = mt_alias.id");
            }
            $selectCountQuery->select("COUNT({$mtAlias}.id)");

            $countSql = str_replace([$mtAlias, 'mt_alias'], [$mtAlias . '_count', 'main'], $selectCountQuery->getSQL());

            $mainQb = $qb;
            // use subquery to optimize performance with offset
            $qb = $this->getConnection()->createQueryBuilder()
                ->select("main.*")
                ->from('(' . $mainQb->getSQL() . ')', 'main');

            $qb->addSelect("($countSql) AS children_count");

            foreach ($selectCountQuery->getParameters() as $pName => $pValue) {
                $qb->setParameter($pName, $pValue, $mapper::getParameterType($pValue));
            }
            foreach ($mainQb->getParameters() as $pName => $pValue) {
                $qb->setParameter($pName, $pValue, $mapper->getParameterType($pValue));
            }
        }

        return Util::arrayKeysToCamelCase($qb->fetchAllAssociative());
    }

    public function getChildrenCount(string $parentId, array $params = []): int
    {
        $params['where'][] = $this->getChildrenWhere($parentId);

        $sp = $this->convertToSelectParams($params);
        return $this->getMapper()->count($this->get(), $sp);
    }

    protected function getChildrenWhere(string $parentId): array
    {
        if (!$this->isMultiParents()) {
            if (empty($parentId)) {
                return [
                    'attribute' => 'parentId',
                    'type'      => 'isNull'
                ];
            }

            return [
                'attribute' => 'parentId',
                'type'      => 'equals',
                'value'     => $parentId
            ];
        }

        if (empty($parentId)) {
            return [
                'attribute' => 'routes',
                'type'      => 'equals',
                'value'     => '[]'
            ];
        }

        return [
            'attribute' => 'routes',
            'type'      => 'like',
            'value'     => '%|' . $parentId . '|"%'
        ];
    }

    public function hasChildren(string $id): bool
    {
        return $this->hasChildrenByIds([$id])[$id];
    }

    public function hasChildrenByIds(array $ids): array
    {
        $result = array_fill_keys($ids, false);
        if (empty($ids)) {
            return $result;
        }

        $qb = $this->getConnection()->createQueryBuilder();
        if ($this->isMultiParents()) {
            $qb->select('DISTINCT h.parent_id')
                ->from($this->hierarchyTableName, 'h')
                ->innerJoin('h', $this->tableName, 't', 't.id = h.entity_id AND t.deleted = :false')
                ->where('h.parent_id IN (:ids)')
                ->andWhere('h.deleted = :false');
        } else {
            $qb->select('DISTINCT parent_id')
                ->from($this->tableName)
                ->where('parent_id IN (:ids)')
                ->andWhere('deleted = :false');
        }

        $parentsIds = $qb
            ->setParameter('ids', $ids, Connection::PARAM_STR_ARRAY)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();

        foreach ($parentsIds as $parentId) {
            $result[$parentId] = true;
        }

        return $result;
    }

    public function getIdsWithChildren(): array
    {
        $qb = $this->getConnection()->createQueryBuilder();
        if ($this->isMultiParents()) {
            $qb->select('DISTINCT h.parent_id')
                ->from($this->hierarchyTableName, 'h')
                ->innerJoin('h', $this->tableName, 't', 't.id = h.entity_id AND t.deleted = :false')
                ->where('h.deleted = :false');
        } else {
            $qb->select('DISTINCT parent_id')
                ->from($this->tableName)
                ->where('parent_id IS NOT NULL')
                ->andWhere('deleted = :false');
        }

        return $qb->setParameter('false', false, ParameterType::BOOLEAN)->fetchFirstColumn();
    }

    public function getIdsWithParent(): array
    {
        if ($this->isMultiParents()) {
            return $this->getConnection()->createQueryBuilder()
                ->select('DISTINCT entity_id')
                ->from($this->hierarchyTableName)
                ->where('deleted = :false')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchFirstColumn();
        }

        return $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from($this->tableName)
            ->where('parent_id IS NOT NULL')
            ->andWhere('deleted = :false')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();
    }

    public function getChildrenCountSql(string $tableAlias): string
    {
        $table = $this->getConnection()->quoteIdentifier($this->isMultiParents() ? $this->hierarchyTableName : $this->tableName);

        return "SELECT COUNT(c1.id) FROM $table c1 WHERE c1.parent_id = $tableAlias.id AND c1.deleted = :false";
    }

    public function getEntitiesParents(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        if ($this->isMultiParents()) {
            $records = $this->getConnection()->createQueryBuilder()
                ->select('entity_id, parent_id')
                ->from($this->hierarchyTableName)
                ->where('deleted = :false')
                ->andWhere('entity_id IN (:ids)')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->setParameter('ids', $ids, Connection::PARAM_STR_ARRAY)
                ->fetchAllAssociative();
        } else {
            $records = $this->getConnection()->createQueryBuilder()
                ->select('id AS entity_id, parent_id')
                ->from($this->tableName)
                ->where('parent_id IS NOT NULL')
                ->andWhere('id IN (:ids)')
                ->setParameter('ids', $ids, Connection::PARAM_STR_ARRAY)
                ->fetchAllAssociative();
        }

        $result = [];
        foreach ($records as $record) {
            $result[$record['entity_id']][] = $record['parent_id'];
        }

        return $result;
    }

    public function getParentRecord(string $id): array
    {
        $qb = $this->getConnection()->createQueryBuilder()->select('p.*');

        if ($this->isMultiParents()) {
            $qb->from($this->hierarchyTableName, 'h')
                ->innerJoin('h', $this->tableName, 'p', 'p.id = h.parent_id')
                ->where('h.entity_id = :id')
                ->andWhere('h.deleted = :false');
        } else {
            $qb->from($this->tableName, 't')
                ->innerJoin('t', $this->tableName, 'p', 'p.id = t.parent_id')
                ->where('t.id = :id');
        }

        $record = $qb
            ->andWhere('p.deleted = :false')
            ->setParameter('id', $id)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAssociative();

        return empty($record) ? [] : $record;
    }

    protected function entityHasArchive(Entity $entity): bool
    {
        return !empty($this->getMetadata()->get(['scopes', $entity->getEntityType(), 'hasArchive']));
    }

    protected function validateIsArchived(Entity $entity): void
    {
        $fieldName = 'isArchived';
        if ($entity->isAttributeChanged($fieldName) && $entity->get($fieldName) == true) {
            // search all childs
            $hasNonArchivedChildren = false;
            foreach ($entity->get('children') as $child) {
                if ($child->get('isArchived') == false) {
                    $hasNonArchivedChildren = true;
                    break;
                }
            }

            if ($hasNonArchivedChildren) {
                $language = $this->getLanguage();
                throw new BadRequest(
                    sprintf($language->translate('childsMustBeArchived', 'exceptions', 'Global'), $language->translate($fieldName, 'fields', $entity->getEntityType()))
                );
            }
        }
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        if ($entity->get('parentId') === '') {
            $entity->set('parentId', null);
        }

        if ($this->isMultiParents()) {
            $parentsIds = $entity->get('parentsIds') ?? [];
        } else {
            $parentsIds = $entity->isAttributeChanged('parentId') && !empty($entity->get('parentId')) ? [$entity->get('parentId')] : [];
        }

        foreach ($parentsIds as $parentId) {
            $ids = array_merge($this->getParentsRecursivelyArray($parentId), [$parentId]);
            if (in_array($entity->get('id'), $ids)) {
                throw new BadRequest("Child record cannot be chosen as a parent.");
            }
        }

        if (!empty($entity->get('childrenIds'))) {
            foreach ($entity->get('childrenIds') as $childId) {
                $ids = array_merge($this->getChildrenRecursivelyArray($childId), [$childId]);
                if (in_array($entity->get('id'), $ids)) {
                    throw new BadRequest("Parent record cannot be chosen as a child.");
                }
            }
        }

        if ($this->entityHasArchive($entity)) {
            $this->validateIsArchived($entity);
        }

        $this->prepareSortOrder($entity);

        if ($entity->isNew()) {
            $routes = $this->calculateRoutes($parentsIds);
            $entity->set('routes', $routes === [''] ? [] : $routes);
        }

        parent::beforeSave($entity, $options);
    }

    protected function prepareSortOrder(Entity $entity): void
    {
        if ($this->getMetadata()->get(['scopes', $entity->getEntityType(), 'type']) !== 'Hierarchy') {
            return;
        }

        if ($entity->get('sortOrder') === null) {
            $entity->set('sortOrder', time() - (new \DateTime('2023-01-01'))->getTimestamp());
        }
    }

    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        if (!$entity->isNew() && !$this->isMultiParents() && $entity->isAttributeChanged('parentId')) {
            $this->buildRoutes($entity->get('id'));
        }
    }

    protected function beforeRelate(Entity $entity, $relationName, $foreign, $data = null, array $options = [])
    {
        parent::beforeRelate($entity, $relationName, $foreign, $data, $options);

        if ($relationName === 'parents') {
            if (is_bool($foreign)) {
                throw new BadRequest("Action blocked. Please, specify {$this->entityType}.");
            }
            $foreign = is_string($foreign) ? $this->get($foreign) : $foreign;
            if (!empty($foreign) && in_array($foreign->get('id'), $this->getChildrenRecursivelyArray($entity->get('id')))) {
                throw new BadRequest("Child record cannot be chosen as a parent.");
            }
        }

        if ($relationName === 'children') {
            if (is_bool($foreign)) {
                throw new BadRequest("Action blocked. Please, specify {$this->entityType}.");
            }
            $foreign = is_string($foreign) ? $this->get($foreign) : $foreign;
            if (!empty($foreign) && in_array($foreign->get('id'), $this->getParentsRecursivelyArray($entity->get('id')))) {
                throw new BadRequest("Parent record cannot be chosen as a child.");
            }
        }
    }

    protected function prepareRoutes(string $id): array
    {
        $parentsIds = [];
        foreach ($this->getParentRows($id) as $row) {
            if (empty($row['deleted'])) {
                $parentsIds[] = $row['id'];
            }
        }

        return $this->calculateRoutes($parentsIds);
    }

    protected function calculateRoutes(array $parentsIds): array
    {
        if (empty($parentsIds)) {
            return [""];
        }

        $routes = [];
        foreach ($parentsIds as $parentId) {
            foreach ($this->prepareRoutes($parentId) as $route) {
                $routes[] = substr($route, 0, -1) . "|{$parentId}|";
            }
        }

        return $routes;
    }

    public function convertToSelectParams($params): array
    {
        return $this->container->get('selectManagerFactory')->create($this->entityType)->getSelectParams($params, true, true);
    }
}