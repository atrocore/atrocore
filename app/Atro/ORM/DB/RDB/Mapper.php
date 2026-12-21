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

namespace Atro\ORM\DB\RDB;

use Atro\Core\Container;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\IdGenerator;
use Atro\ORM\DB\MapperInterface;
use Atro\ORM\DB\RDB\Query\QueryConverter;
use Atro\ORM\DB\RDB\QueryCallbacks\JoinManyToMany;
use Atro\Core\Utils\Util;
use Atro\Core\Utils\Metadata;
use Atro\Repositories\Attribute;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\IEntity;

class Mapper implements MapperInterface
{
    protected Container $container;
    protected EntityManager $em;
    protected Connection $connection;
    protected EntityFactory $entityFactory;
    protected QueryConverter $queryConverter;
    private array $singleParentHierarchy = [];

    public function __construct(EntityManager $entityManager, EntityFactory $entityFactory, Container $container)
    {
        $this->em            = $entityManager;
        $this->entityFactory = $entityFactory;
        $this->container     = $container;

        $this->connection     = $container->get('connection');
        $this->queryConverter = new QueryConverter($this->entityFactory, $container->get('connection'));
    }

    public function selectById(IEntity $entity, string $id, $params = []): ?IEntity
    {
        $params['whereClause']['id'] = $id;

        $res = $this->select($entity, $params);
        if (empty($res[0])) {
            return null;
        }

        $row = $res[0];

        $entity->set($row);
        $entity->setAsFetched();

        return $entity;
    }

    public function select(IEntity $entity, array $params): array
    {
        $qb = $this->createSelectQueryBuilder($entity, $params);

        try {
            $rows = $qb->fetchAllAssociative();
        } catch (\Throwable $e) {
            $sql = $qb->getSQL();
            $this->error("RDB SELECT failed for SQL: $sql");
            throw $e;
        }

        $result = [];
        foreach ($rows as $k => $row) {
            $result[$k]['__seed'] = $entity;
            foreach ($row as $field => $value) {
                $result[$k][$this->getQueryConverter()->aliasToField($field)] = $value;
            }
        }

        return $result;
    }

    public function createSelectQueryBuilder(IEntity $entity, array $params, bool $innerSql = false): QueryBuilder
    {
        try {
            $queryData = $this->getQueryConverter()->createSelectQuery($entity->getEntityType(), $params, !empty($params['withDeleted']));
        } catch (\Throwable $e) {
            $this->error("RDB QUERY failed: {$e->getMessage()}");
            throw $e;
        }

        // The connection used for saving and for selecting can be different. That's why it's better to use the connection from the Query Converter.
        $conn = $this->getQueryConverter()->getConnection();

        $qb = $conn->createQueryBuilder();

        foreach ($queryData['select'] ?? [] as $item) {
            $qb->addSelect($item);
        }

        if (!empty($queryData['distinct'])) {
            $qb->distinct();
        }

        $qb->from($conn->quoteIdentifier($queryData['table']['tableName']), $queryData['table']['tableAlias']);
        if ($queryData['where'] !== '' && $queryData['where'] !== null) {
            $qb->andWhere($queryData['where']);
        }

        if (!empty($queryData['joins'])) {
            foreach ($queryData['joins'] as $v) {
                $qb->add('join', [
                    $v['fromAlias'] => [
                        'joinType'      => $v['type'],
                        'joinTable'     => $v['table'],
                        'joinAlias'     => $v['alias'],
                        'joinCondition' => $v['condition'],
                    ],
                ], true);
            }
        }

        foreach ($queryData['parameters'] ?? [] as $parameterName => $value) {
            $qb->setParameter($parameterName, $value, self::getParameterType($value));
        }

        if (isset($queryData['offset'])) {
            $qb->setFirstResult($params['offset']);
        }

        if (isset($queryData['limit'])) {
            $qb->setMaxResults($params['limit']);
        }

        if (!empty($queryData['order'])) {
            if (is_string($queryData['order'])) {
                $qb->add('orderBy', $queryData['order'], true);
            } elseif (is_array($queryData['order'])) {
                foreach ($queryData['order'] as $v) {
                    $qb->add('orderBy', $v, true);
                }
            }
        }

        if (!empty($queryData['groupBy'])) {
            $qb->groupBy($queryData['groupBy']);
        }

        $deferredSelects = [];

        // select parent_id if single parent hierarchy
        if ($this->isSingleParentHierarchy($entity) && empty($params['aggregation']) && empty($params['disableParentLoad']) && !$innerSql) {
            $tableName = $this->getQueryConverter()->toDb($entity->getEntityType());
            $ta        = $this->getQueryConverter()::TABLE_ALIAS;
            $relAlias1 = 'hierarchy_alias_' . Util::generateUniqueHash();
            $relAlias2 = 'alias_' . Util::generateUniqueHash();

            if (!empty($queryData['lookupSubqueries'])) {
                $parentFilter = "FROM {$tableName}_hierarchy $relAlias1 WHERE $relAlias1.entity_id=$ta.id AND $relAlias1.deleted=:false";
                $deferredSelects[] = "(SELECT $relAlias1.parent_id $parentFilter ORDER BY $relAlias1.parent_id LIMIT 1) AS " . $this->getQueryConverter()->fieldToAlias('parentId');
                $deferredSelects[] = "(SELECT $relAlias2.name FROM {$tableName}_hierarchy $relAlias1 INNER JOIN $tableName $relAlias2 ON $relAlias2.id=$relAlias1.parent_id WHERE $relAlias1.entity_id=$ta.id AND $relAlias1.deleted=:false ORDER BY $relAlias1.parent_id LIMIT 1) AS " . $this->getQueryConverter()->fieldToAlias('parentName');
            } else {
                $qb->addSelect("$relAlias1.parent_id AS " . $this->getQueryConverter()->fieldToAlias('parentId'));                     // nosemgrep: php.doctrine.security.audit.doctrine-orm-dangerous-query.doctrine-orm-dangerous-query
                $qb->addSelect("$relAlias2.name AS " . $this->getQueryConverter()->fieldToAlias('parentName'));                        // nosemgrep: php.doctrine.security.audit.doctrine-orm-dangerous-query.doctrine-orm-dangerous-query
                $qb->leftJoin($ta, "{$tableName}_hierarchy", $relAlias1, "$ta.id=$relAlias1.entity_id AND $relAlias1.deleted=:false"); // nosemgrep: php.doctrine.security.audit.doctrine-orm-dangerous-query.doctrine-orm-dangerous-query
                $qb->leftJoin($relAlias1, $tableName, $relAlias2, "$relAlias2.id=$relAlias1.parent_id AND $relAlias1.deleted=:false"); // nosemgrep: php.doctrine.security.audit.doctrine-orm-dangerous-query.doctrine-orm-dangerous-query
            }
            $qb->setParameter('false', false, ParameterType::BOOLEAN);
        }

        if (!empty($params['callbacks']) && !$innerSql) {
            foreach ($params['callbacks'] as $callback) {
                call_user_func($callback, $qb, $entity, $params, $this);
            }
        }

        if (!empty($queryData['lookupJoins'])) {
            $deferredSelects = array_merge($deferredSelects, $this->applyLookupJoins($qb, $queryData['lookupJoins']));
        }

        if (!empty($deferredSelects)) {
            $this->addDeferredSelects($qb, $deferredSelects, $innerSql);
        }

        if (!empty($params['subQueryCallbacks']) && empty($params['aggregation'])) {
            $oldQb          = $qb;
            $mainTableAlias = $this->getQueryConverter()->getMainTableAlias();
            $oldQb->addSelect("$mainTableAlias.id as id");


            $sql = preg_replace(
                '/\b' . preg_quote($mainTableAlias, '/') . '\b/',
                't_subquery',
                $oldQb->getSQL()
            );

            $qb = $conn->createQueryBuilder()
                ->select("$mainTableAlias.*") // nosemgrep: php.doctrine.security.audit.doctrine-orm-dangerous-query.doctrine-orm-dangerous-query
                ->from('(' . $sql . ')', $mainTableAlias); // nosemgrep: php.doctrine.security.audit.doctrine-orm-dangerous-query.doctrine-orm-dangerous-query

            foreach ($oldQb->getParameters() as $pName => $pValue) {
                $qb->setParameter($pName, $pValue, $this->getParameterType($pValue));
            }

            foreach ($params['subQueryCallbacks'] as $callback) {
                call_user_func($callback, $qb, $entity, $params, $this);
            }
        }

        return $qb;
    }

    protected function addDeferredSelects(QueryBuilder $qb, array $deferredSelects, bool $inline): void
    {
        if (!$inline && $this->isPageLookupAllowed($qb)) {
            $this->restrictToPage($qb);
        }

        foreach ($deferredSelects as $item) {
            $qb->addSelect($item);
        }
    }

    protected function isPageLookupAllowed(QueryBuilder $qb): bool
    {
        return $qb->getFirstResult() > 0
            && $qb->getMaxResults() !== null
            && !$qb->getQueryPart('distinct')
            && empty($qb->getQueryPart('groupBy'))
            && $qb->getQueryPart('having') === null;
    }

    protected function restrictToPage(QueryBuilder $qb): void
    {
        $ta = QueryConverter::TABLE_ALIAS;
        $orderBy = implode(' ', $qb->getQueryPart('orderBy'));

        $pageSelects = ["$ta.id AS atro_page_id"];
        foreach ($qb->getQueryPart('select') as $item) {
            $label = $this->splitSelectItem($item)[1] ?? null;
            if ($label !== null && preg_match('/(?<![\w.])' . preg_quote($label, '/') . '\b/', $orderBy)) {
                $pageSelects[] = $item;
            }
        }

        $pageQb = clone $qb;
        $pageQb->select($pageSelects);
        $pageCondition = "$ta.id IN (SELECT atro_page.atro_page_id FROM ({$pageQb->getSQL()}) atro_page)";

        $qb->setFirstResult(0);
        $qb->setMaxResults(null);

        $joinParts = $qb->getQueryPart('join');
        $usedJoins = $this->getUsedJoinAliases($joinParts, implode(' ', $qb->getQueryPart('select')) . ' ' . $orderBy);
        $where = (string)$qb->getQueryPart('where');
        if (!empty(array_intersect_key($this->getReferencedAliases($where), $usedJoins))) {
            $qb->andWhere($pageCondition);
            return;
        }

        $qb->where($pageCondition);
        $qb->resetQueryPart('join');
        foreach ($joinParts as $fromAlias => $fromJoins) {
            foreach ($fromJoins as $join) {
                if (isset($usedJoins[$join['joinAlias']])) {
                    $qb->add('join', [$fromAlias => $join], true);
                }
            }
        }
    }

    protected function getUsedJoinAliases(array $joinParts, string $sql): array
    {
        $joins = [];
        foreach ($joinParts as $fromAlias => $fromJoins) {
            foreach ($fromJoins as $join) {
                $joins[$join['joinAlias']] = array_merge($this->getReferencedAliases((string)$join['joinCondition']), [$fromAlias => true]);
            }
        }

        $used = [];
        $pending = array_keys(array_intersect_key($this->getReferencedAliases($sql), $joins));
        while (($alias = array_pop($pending)) !== null) {
            if (isset($used[$alias])) {
                continue;
            }
            $used[$alias] = true;
            array_push($pending, ...array_keys(array_intersect_key($joins[$alias], $joins)));
        }

        return $used;
    }

    protected function applyLookupJoins(QueryBuilder $qb, array $lookupJoins): array
    {
        $joinParts = $qb->getQueryPart('join');

        $context = (string)$qb->getQueryPart('where') . ' ' . (string)$qb->getQueryPart('having') . ' '
            . implode(' ', $qb->getQueryPart('orderBy')) . ' ' . implode(' ', $qb->getQueryPart('groupBy'));

        $knownAliases = array_fill_keys(array_merge([QueryConverter::TABLE_ALIAS], array_keys($lookupJoins)), true);
        foreach ($joinParts as $fromJoins) {
            foreach ($fromJoins as $join) {
                $knownAliases[$join['joinAlias']] = true;
                $context .= ' ' . $join['joinCondition'];
            }
        }

        $kept = array_intersect_key($this->getReferencedAliases($context), $lookupJoins);

        $selects = $qb->getQueryPart('select');
        $selectAliases = [];
        foreach ($selects as $i => $item) {
            $aliases = array_intersect_key($this->getReferencedAliases($item), $knownAliases);
            $itemLookupAliases = array_intersect_key($aliases, $lookupJoins);
            if (empty($itemLookupAliases)) {
                continue;
            }

            if (count($aliases) !== 1 || $this->splitSelectItem($item) === null) {
                $kept += $itemLookupAliases;
                continue;
            }

            $selectAliases[$i] = array_key_first($aliases);
        }

        $subqueries = [];
        foreach ($selectAliases as $i => $alias) {
            if (isset($kept[$alias])) {
                continue;
            }

            $join = $lookupJoins[$alias];
            [$expression, $label] = $this->splitSelectItem($selects[$i]);
            $subqueries[] = "(SELECT $expression FROM {$join['table']} $alias WHERE {$join['condition']}) AS $label";
            unset($selects[$i]);
        }
        $qb->select(array_values($selects));

        if (empty($kept)) {
            return $subqueries;
        }

        $qb->resetQueryPart('join');
        foreach (array_keys($kept) as $alias) {
            $join = $lookupJoins[$alias];
            $qb->add('join', [
                $join['fromAlias'] => [
                    'joinType'      => $join['type'],
                    'joinTable'     => $join['table'],
                    'joinAlias'     => $join['alias'],
                    'joinCondition' => $join['condition'],
                ],
            ], true);
        }
        foreach ($joinParts as $fromAlias => $fromJoins) {
            foreach ($fromJoins as $join) {
                $qb->add('join', [$fromAlias => $join], true);
            }
        }

        return $subqueries;
    }

    protected function splitSelectItem(string $item): ?array
    {
        if (!preg_match('/^(.*\S)\s+AS\s+(\w+)\s*$/is', $item, $matches)) {
            return null;
        }

        return [$matches[1], $matches[2]];
    }

    protected function getReferencedAliases(string $sql): array
    {
        preg_match_all('/(?<![\w.])([A-Za-z_][\w]*)\./', $sql, $matches);

        return array_fill_keys($matches[1], true);
    }

    protected function isSingleParentHierarchy(IEntity $entity): bool
    {
        if (!isset($this->singleParentHierarchy[$entity->getEntityType()])) {
            $scopeDefs                                             = $this->getMetadata()->get(['scopes', $entity->getEntityType()], []);
            $this->singleParentHierarchy[$entity->getEntityType()] = !empty($scopeDefs['type']) && $scopeDefs['type'] === 'Hierarchy' && empty($scopeDefs['multiParents']);
        }

        return $this->singleParentHierarchy[$entity->getEntityType()];
    }

    public function count(IEntity $entity, array $params = []): int
    {
        $params['aggregation']        = 'COUNT';
        $params['aggregationBy']      = 'id';
        $params['skipBelongsToJoins'] = true;

        $res = $this->select($entity, $params);
        foreach ($res as $row) {
            $count = $row[QueryConverter::AGGREGATE_VALUE] ?? 0;
            return (int)$count;
        }

        return 0;
    }

    public function selectRelated(IEntity $entity, string $relationName, array $params = [], bool $totalCount = false)
    {
        $relOpt = $entity->relations[$relationName];

        if (!isset($relOpt['type'])) {
            throw new \LogicException("Missing 'type' in definition for relationship {$relationName} in " . $entity->getEntityType() . " entity");
        }

        if ($relOpt['type'] !== IEntity::BELONGS_TO_PARENT) {
            if (!isset($relOpt['entity'])) {
                throw new \LogicException("Missing 'entity' in definition for relationship {$relationName} in " . $entity->getEntityType() . " entity");
            }

            $relEntityName = (!empty($relOpt['class'])) ? $relOpt['class'] : $relOpt['entity'];
            $relEntity     = $this->entityFactory->create($relEntityName);

            if (!$relEntity) {
                return null;
            }
        }

        if ($totalCount) {
            $params['aggregation']   = 'COUNT';
            $params['aggregationBy'] = 'id';
        }

        if (empty($params['whereClause'])) {
            $params['whereClause'] = [];
        }

        $relType = $relOpt['type'];

        $keySet = $this->getKeys($entity, $relationName);

        $key        = $keySet['key'];
        $foreignKey = $keySet['foreignKey'];

        switch ($relType) {
            case IEntity::BELONGS_TO:
                $params['whereClause'][$foreignKey] = $entity->get($key);
                $params['offset']                   = 0;
                $params['limit']                    = 1;

                $rows = $this->select($relEntity, $params);

                if ($rows) {
                    foreach ($rows as $row) {
                        if (!$totalCount) {
                            $relEntity->set($row);
                            $relEntity->setAsFetched();
                            return $relEntity;
                        } else {
                            return $row[QueryConverter::AGGREGATE_VALUE];
                        }
                    }
                }
                return null;
            case IEntity::HAS_MANY:
            case IEntity::HAS_CHILDREN:
            case IEntity::HAS_ONE:
                $params['whereClause'][$foreignKey] = $entity->get($key);

                if ($relType == IEntity::HAS_CHILDREN) {
                    $foreignType                         = $keySet['foreignType'];
                    $params['whereClause'][$foreignType] = $entity->getEntityType();
                }

                if ($relType == IEntity::HAS_ONE) {
                    $params['offset'] = 0;
                    $params['limit']  = 1;
                }

                $resultArr = [];

                $rows = $this->select($relEntity, $params);
                if ($rows) {
                    if (!$totalCount) {
                        $resultArr = $rows;
                    } else {
                        foreach ($rows as $row) {
                            return $row[QueryConverter::AGGREGATE_VALUE];
                        }
                    }
                }

                if ($relType == IEntity::HAS_ONE) {
                    if (count($resultArr)) {
                        $relEntity->set($resultArr[0]);
                        $relEntity->setAsFetched();
                        return $relEntity;
                    }
                    return null;
                } else {
                    return $resultArr;
                }

            case IEntity::MANY_MANY:
                $params['relationName'] = $relOpt['relationName'];
                $params['callbacks'][]  = [new JoinManyToMany($entity, $relationName, $keySet), 'run'];

                $resultArr = [];
                $rows      = $this->select($relEntity, $params);
                if ($rows) {
                    if (!$totalCount) {
                        $resultArr = $rows;
                    } else {
                        foreach ($rows as $row) {
                            return $row[QueryConverter::AGGREGATE_VALUE];
                        }
                    }
                }
                return $resultArr;
            case IEntity::BELONGS_TO_PARENT:
                $foreignEntityType = $entity->get($keySet['typeKey']);
                $foreignEntityId   = $entity->get($key);
                if (!$foreignEntityType || !$foreignEntityId) {
                    return null;
                }
                $params['whereClause'][$foreignKey] = $foreignEntityId;
                $params['offset']                   = 0;
                $params['limit']                    = 1;

                $relEntity = $this->entityFactory->create($foreignEntityType);

                $rows = $this->select($relEntity, $params);

                if ($rows) {
                    foreach ($rows as $row) {
                        if (!$totalCount) {
                            $relEntity->set($row);
                            return $relEntity;
                        } else {
                            return $row[QueryConverter::AGGREGATE_VALUE];
                        }
                    }
                }
                return null;
        }

        return null;
    }

    public function countRelated(IEntity $entity, string $relName, array $params): int
    {
        $res = $this->selectRelated($entity, $relName, $params, true);
        return (int)$res;
    }

    /**
     * @deprecated
     */
    public function addRelation(IEntity $entity, string $relName, string $id = null, IEntity $relEntity = null, array $data = null): bool
    {
        if (!is_null($relEntity)) {
            $id = $relEntity->id;
        }

        if (empty($id) || empty($relName)) {
            return false;
        }

        $relOpt = $entity->relations[$relName];

        if (!isset($relOpt['entity']) || !isset($relOpt['type'])) {
            return false;
        }

        $relType = $relOpt['type'];

        $className = (!empty($relOpt['class'])) ? $relOpt['class'] : $relOpt['entity'];

        if (is_null($relEntity)) {
            $relEntity = $this->entityFactory->create($className);
            if (!$relEntity) {
                return false;
            }
            $relEntity->id = $id;
        }

        $keySet = $this->getKeys($entity, $relName);

        if ($relType !== IEntity::MANY_MANY) {
            return false;
        }

        $nearKey    = $keySet['nearKey'];
        $distantKey = $keySet['distantKey'];

        $relTable = $this->toDb($relOpt['relationName']);

        $qb = $this->connection->createQueryBuilder();
        $qb->insert($relTable);

        $qb->setValue('id', ":id")
            ->setParameter('id', IdGenerator::uuid());

        $qb->setValue($this->toDb($nearKey), ":$nearKey")
            ->setParameter($nearKey, $entity->id);

        $qb->setValue($this->toDb($distantKey), ":$distantKey")
            ->setParameter($distantKey, $relEntity->id);

        $qb->setValue('created_at', ":currentDate")
            ->setValue('modified_at', ":currentDate")
            ->setParameter('currentDate', date('Y-m-d H:i:s'));

        $qb->setValue('created_by_id', ":userId")
            ->setValue('modified_by_id', ":userId")
            ->setParameter('userId', $this->entityFactory->getEntityManager()->getUser()->get('id'));

        if (!empty($relOpt['conditions']) && is_array($relOpt['conditions'])) {
            foreach ($relOpt['conditions'] as $f => $v) {
                $qb->setValue($this->toDb($f), ":$f")->setParameter($f, $v);
            }
        }
        if (!empty($data) && is_array($data)) {
            foreach ($data as $column => $columnValue) {
                $qb->setValue($this->toDb($column), ":$column")->setParameter($column, $columnValue);
            }
        }

        try {
            $this->executeWrite($qb->getSQL(), $qb->getParameters(), $qb->getParameterTypes());
        } catch (\Throwable $e) {
            $sql = $qb->getSQL();
            $this->error("RDB addRelation failed for SQL: $sql");
            throw $e;
        }

        return true;
    }

    /**
     * @deprecated
     */
    public function removeRelation(IEntity $entity, string $relationName, string $id = null, bool $all = false, IEntity $relEntity = null): bool
    {
        if (!is_null($relEntity)) {
            $id = $relEntity->id;
        }

        if (empty($id) && empty($all) || empty($relationName)) {
            return false;
        }

        $relOpt = $entity->relations[$relationName];

        if (!isset($relOpt['entity']) || !isset($relOpt['type'])) {
            throw new \LogicException("Not appropriate definition for relationship {$relationName} in " . $entity->getEntityType() . " entity");
        }

        $relType = $relOpt['type'];

        $className = (!empty($relOpt['class'])) ? $relOpt['class'] : $relOpt['entity'];

        if (is_null($relEntity)) {
            $relEntity = $this->entityFactory->create($className);
            if (!$relEntity) {
                return false;
            }
            $relEntity->id = $id;
        }

        $keySet = $this->getKeys($entity, $relationName);

        if ($relType !== IEntity::MANY_MANY) {
            return false;
        }

        $nearKey    = $keySet['nearKey'];
        $distantKey = $keySet['distantKey'];

        $relTable = $this->toDb($relOpt['relationName']);

        $qb = $this->connection->createQueryBuilder();
        $qb->where("{$this->toDb($nearKey)} = :$nearKey");
        $qb->setParameter($nearKey, $entity->id, self::getParameterType($entity->id));

        if (empty($all)) {
            $qb->andWhere("{$this->toDb($distantKey)} = :$distantKey");
            $qb->setParameter($distantKey, $id, self::getParameterType($id));
        }

        if (!empty($relOpt['conditions']) && is_array($relOpt['conditions'])) {
            foreach ($relOpt['conditions'] as $f => $v) {
                $qb->andWhere("{$this->toDb($f)} = :$f");
                $qb->setParameter($f, $v, self::getParameterType($v));
            }
        }

        // delete prev
        $qb1 = clone $qb;
        $qb1->delete($this->connection->quoteIdentifier($relTable))
            ->andWhere('deleted = :true')
            ->setParameter('true', true, ParameterType::BOOLEAN);
        try {
            $this->executeWrite($qb1->getSQL(), $qb1->getParameters(), $qb1->getParameterTypes());
        } catch (\Throwable $e) {
            $sql = $qb1->getSQL();
            $this->error("RDB removeRelation failed for SQL: $sql");
            throw $e;
        }

        // update current
        $qb2 = clone $qb;
        $qb2
            ->update($this->connection->quoteIdentifier($relTable))
            ->set('deleted', ':true')
            ->set('modified_at', ':currentDate')
            ->set('modified_by_id', ':userId')
            ->setParameter('true', true, ParameterType::BOOLEAN)
            ->setParameter('currentDate', date('Y-m-d H:i:s'))
            ->setParameter('userId', $this->entityFactory->getEntityManager()->getUser()->get('id'));

        try {
            $this->executeWrite($qb2->getSQL(), $qb2->getParameters(), $qb2->getParameterTypes());
        } catch (\Throwable $e) {
            $sql = $qb2->getSQL();
            $this->error("RDB removeRelation failed for SQL: $sql");
            throw $e;
        }

        return true;
    }

    public function insert(IEntity $entity, bool $ignoreDuplicate = false): bool
    {
        $dataArr = [];
        $attrs   = [];

        foreach ($this->toValueMap($entity) as $attribute => $value) {
            if (!empty($entity->fields[$attribute]['attributeId'])) {
                $attrs[$attribute] = $value;
            } else {
                $dataArr[$attribute] = $value;
            }
        }

        if (!empty($dataArr)) {
            $qb = $this->connection->createQueryBuilder();

            $qb->insert($this->connection->quoteIdentifier($this->toDb($entity->getEntityType())));
            foreach ($dataArr as $field => $value) {
                $value = $this->prepareValueForUpdate($entity->getAttributeType($field), $value);
                $qb->setValue($this->connection->quoteIdentifier($this->toDb($field)), ":i_$field");
                $qb->setParameter("i_$field", $value, self::getParameterType($value));
            }

            $sql = $qb->getSQL();

            if ($ignoreDuplicate) {
                if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                    $sql .= ' ON CONFLICT DO NOTHING';
                } else {
                    $sql = str_replace('INSERT INTO', 'INSERT IGNORE INTO', $sql);
                }
            }

            try {
                $this->executeWrite($sql, $qb->getParameters(), $qb->getParameterTypes());
            } catch (\Throwable $e) {
                $sql = $qb->getSQL();
                $this->error("RDB INSERT failed for SQL: $sql. Message: {$e->getMessage()}");
                throw $e;
            }
        }

        $this->upsertAttributes($attrs, $entity);

        return true;
    }

    public function update(IEntity $entity): bool
    {
        $setArr = [];
        $attrs  = [];

        foreach ($this->toValueMap($entity) as $attribute => $value) {
            if ($attribute == 'id') {
                continue;
            }
            $type = $entity->getAttributeType($attribute);

            if ($type == IEntity::FOREIGN) {
                continue;
            }

            if (!$entity->isAttributeChanged($attribute) && $type !== IEntity::JSON_OBJECT) {
                continue;
            }

            if (!empty($entity->fields[$attribute]['attributeId'])) {
                $attrs[$attribute] = $value;
            } else {
                $setArr[$attribute] = $this->prepareValueForUpdate($type, $value);
            }
        }

        if (!empty($setArr)) {
            $qb = $this->connection->createQueryBuilder();

            $qb->update($this->connection->quoteIdentifier($this->toDb($entity->getEntityType())));
            foreach ($setArr as $field => $value) {
                $qb->set($this->connection->quoteIdentifier($this->toDb($field)), ":u_$field");
                $qb->setParameter("u_$field", $value, self::getParameterType($value));
            }

            $qb->where('id = :id');
            $qb->setParameter('id', $entity->id, self::getParameterType($entity->id));

            if ($entity->getAttributeType('deleted') === IEntity::BOOL) {
                $qb->andWhere('deleted = :deleted');
                $qb->setParameter('deleted', false, self::getParameterType(false));
            }

            try {
                $this->executeWrite($qb->getSQL(), $qb->getParameters(), $qb->getParameterTypes());
            } catch (\Throwable $e) {
                $sql = $qb->getSQL();
                $this->error("RDB UPDATE failed for SQL: $sql");
                throw $e;
            }
        }

        $this->upsertAttributes($attrs, $entity);

        return true;
    }

    public function delete(IEntity $entity): bool
    {
        $qb = $this->connection->createQueryBuilder();

        $qb->delete($this->connection->quoteIdentifier($this->toDb($entity->getEntityType())))
            ->where('id = :id')
            ->setParameter('id', $entity->id, self::getParameterType($entity->id));

        try {
            $this->executeWrite($qb->getSQL(), $qb->getParameters(), $qb->getParameterTypes());
        } catch (\Throwable $e) {
            $sql = $qb->getSQL();
            $this->error("RDB DELETE failed for SQL: $sql");
            throw $e;
        }

        return true;
    }

    /**
     * Uses its own savepoint so a caught error does not abort the outer transaction (PostgreSQL behaviour).
     */
    public function executeWrite(string $sql, array $params, array $types): void
    {
        if (!$this->connection->isTransactionActive()) {
            $this->connection->executeStatement($sql, $params, $types);
            return;
        }

        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement($sql, $params, $types);
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    protected function upsertAttributes(array $attrs, IEntity $entity): void
    {
        /* @var $attributeRepository Attribute */
        $attributeRepository = $this->em->getRepository('Attribute');

        $values = [];

        foreach ($attrs as $key => $value) {
            if ($value !== null && $entity->fields[$key]['type'] === 'jsonArray') {
                $value = json_encode($value);
            }

            $attributeId = $entity->fields[$key]['attributeId'];

            if (empty($entity->fields[$key]['column'])) {
                if (!$attributeRepository->hasAttributeValue($entity->getEntityName(), $entity->id, $attributeId)) {
                    $attributeRepository->addAttributeValue($entity->getEntityName(), $entity->id, $attributeId);
                }
            } else {
                $values[$attributeId][$key] = $value;
            }
        }

        foreach ($values as $attributeId => $fieldValues) {
            $attributeRepository->upsertAttributeValue($entity, $attributeId, $fieldValues);
        }

        foreach ($entity->_originalInput->__attributesToRemove ?? [] as $attributeId) {
            $attributeRepository->removeAttributeValue($entity->getEntityName(), $entity->get('id'), $attributeId);
        }
    }

    public static function getParameterType($value): ?int
    {
        if (is_bool($value)) {
            return ParameterType::BOOLEAN;
        }

        if (is_array($value)) {
            $res = Connection::PARAM_INT_ARRAY;
            if (!empty($value[0]) && is_string($value[0])) {
                $res = Connection::PARAM_STR_ARRAY;
            }
            return $res;
        }

        if (is_string($value)) {
            return ParameterType::STRING;
        }

        if ($value === null) {
            return ParameterType::NULL;
        }

        return null;
    }

    public function toValueMap(IEntity $entity, bool $onlyStorable = true): array
    {
        $data = [];
        foreach ($entity->getAttributes() as $attribute => $defs) {
            if ($entity->has($attribute)) {
                if ($onlyStorable) {
                    if (
                        !empty($defs['notStorable'])
                        || !empty($defs['autoincrement'])
                        || isset($defs['source']) && $defs['source'] != 'db'
                    ) {
                        continue;
                    }
                    if ($defs['type'] == IEntity::FOREIGN) {
                        continue;
                    }
                }
                $data[$attribute] = $entity->get($attribute);
            }
        }

        return $data;
    }

    public function prepareValueForUpdate($type, $value)
    {
        if ($type == IEntity::JSON_ARRAY && is_array($value)) {
            $value = json_encode($value, \JSON_UNESCAPED_UNICODE);
        } else {
            if ($type == IEntity::JSON_OBJECT && (is_array($value) || $value instanceof \stdClass)) {
                $value = json_encode($value, \JSON_UNESCAPED_UNICODE);
            }
        }

        return $value;
    }

    public function toDb(string $field): string
    {
        return $this->getQueryConverter()->toDb($field);
    }

    public function getKeys(IEntity $entity, string $relationName): array
    {
        return $this->getQueryConverter()->getKeys($entity, $relationName);
    }

    public function getQueryConverter(): QueryConverter
    {
        return $this->queryConverter;
    }

    public function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }

    public function getEntityFactory(): EntityFactory
    {
        return $this->entityFactory;
    }

    protected function getConfig(): Config
    {
        return $this->container->get('config');
    }

    protected function error(string $message): void
    {
        if (!empty($GLOBALS['debug'])) {
            $GLOBALS['log']->error($message);
        }
    }
}
