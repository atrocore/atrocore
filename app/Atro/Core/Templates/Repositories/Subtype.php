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

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\NotFound;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Espo\ORM\Entity;
use Espo\ORM\IEntity;

class Subtype extends Base
{
    public function save(Entity $entity, array $options = [])
    {
        $connection = $this->getDbal();

        $connection->beginTransaction();
        try {
            $supertypeRecord = $this->saveSupertypeRecord($entity, $options);

            $result = true;
            if ($entity->isNew() || $this->hasOwnChanges($entity)) {
                $result = parent::save($entity, $options);
            }

            $this->populateFromSupertypeRecord($entity, $supertypeRecord);

            $this->getEntityManager()->getMemoryStorage()->set(
                Base::getSubtypeRecordCacheKey($this->getSupertypeName(), (string)$entity->get('id')),
                $entity
            );

            $this->getEntityManager()->getRepository($this->getSupertypeName())->completeDeferredSave($supertypeRecord, $options);

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $result;
    }

    public function remove(Entity $entity, array $options = [])
    {
        throw new BadRequest($this->translateException('subtypeCanBeDeletedViaSupertypeOnly'));
    }

    public function hasDeletedRecordsToClear(): bool
    {
        return false;
    }

    public function clearDeletedRecords(): void
    {
    }

    protected function whereNotDeleted(QueryBuilder $qb, string $alias): void
    {
        $dbal = $this->getDbal();

        $qb->innerJoin($alias, $dbal->quoteIdentifier($this->getMapper()->toDb($this->getSupertypeName())), 'st', "st.id = $alias.id")
            ->andWhere('st.deleted = :false')
            ->setParameter('false', false, ParameterType::BOOLEAN);
    }

    public function clearEntityField(string $field): void
    {
        $dbal = $this->getDbal();

        $table          = $dbal->quoteIdentifier($this->getMapper()->toDb($this->entityType));
        $supertypeTable = $dbal->quoteIdentifier($this->getMapper()->toDb($this->getSupertypeName()));
        $column         = $dbal->quoteIdentifier($this->getMapper()->toDb($field));

        $dbal->createQueryBuilder()
            ->update($table)
            ->set($column, ':null')
            ->where("$column IS NOT NULL")
            ->andWhere("id IN (SELECT id FROM $supertypeTable WHERE deleted = :false)")
            ->setParameter('null', null, ParameterType::NULL)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->executeQuery();
    }

    public function getLinkedIds(string $field, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $column = $this->getMapper()->toDb($field);

        $rows = $this->createSupertypeJoinQuery()
            ->select('t.id', 't.' . $this->getDbal()->quoteIdentifier($column) . ' AS foreign_id')
            ->andWhere('t.id IN (:ids)')
            ->andWhere('t.' . $this->getDbal()->quoteIdentifier($column) . ' IS NOT NULL')
            ->setParameter('ids', array_values($ids), Connection::PARAM_STR_ARRAY)
            ->fetchAllAssociative();

        return array_column($rows, 'foreign_id', 'id');
    }

    public function getReferencingIds(string $field, array $referencedIds): array
    {
        if (empty($referencedIds)) {
            return [];
        }

        $column = $this->getMapper()->toDb($field);

        $rows = $this->createSupertypeJoinQuery()
            ->select('t.id', 't.' . $this->getDbal()->quoteIdentifier($column) . ' AS foreign_id')
            ->andWhere('t.' . $this->getDbal()->quoteIdentifier($column) . ' IN (:referencedIds)')
            ->orderBy('t.id')
            ->setParameter('referencedIds', array_values($referencedIds), Connection::PARAM_STR_ARRAY)
            ->fetchAllAssociative();

        return array_column($rows, 'foreign_id', 'id');
    }

    protected function createSupertypeJoinQuery()
    {
        $dbal = $this->getDbal();

        return $dbal->createQueryBuilder()
            ->from($dbal->quoteIdentifier($this->getMapper()->toDb($this->entityType)), 't')
            ->innerJoin('t', $dbal->quoteIdentifier($this->getMapper()->toDb($this->getSupertypeName())), 's', 's.id = t.id')
            ->where('s.deleted = :false')
            ->setParameter('false', false, ParameterType::BOOLEAN);
    }

    public function getSupertypeName(): string
    {
        return $this->getMetadata()->get(['scopes', $this->entityType, 'supertypeId']);
    }

    public function getTypeOption(): string
    {
        return (string)$this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', 'type', 'default']);
    }

    public function getSupertypeAttributes(Entity $entity): array
    {
        $attributes = [];
        foreach ($entity->getAttributes() as $attribute => $defs) {
            if (
                ($defs['type'] ?? null) === IEntity::FOREIGN
                && ($defs['relation'] ?? null) === 'supertype'
                && !empty($defs['proxyType'])
                && !in_array($attribute, ['deleted', 'type'], true)
            ) {
                $attributes[] = $attribute;
            }
        }

        return $attributes;
    }

    protected function getSupertypeLinkMultipleAttributes(): array
    {
        $attributes = [];
        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $field => $defs) {
            if (!empty($defs['supertypeField']) && ($defs['type'] ?? null) === 'linkMultiple') {
                $attributes[] = $field . 'Ids';
                $attributes[] = $field . 'Columns';
            }
        }

        return $attributes;
    }

    protected function getSupertypeNotStorableAttributes(Entity $supertypeRecord): array
    {
        $attributes = [];
        foreach ($supertypeRecord->getAttributes() as $attribute => $defs) {
            if (!empty($defs['notStorable']) && $attribute !== 'id') {
                $attributes[] = $attribute;
            }
        }

        return $attributes;
    }

    protected function afterEntityPopulated(Entity $entity): void
    {
        parent::afterEntityPopulated($entity);

        $repository = $this->getEntityManager()->getRepository($this->getSupertypeName());
        if ($repository instanceof Base) {
            $repository->afterEntityPopulated($entity);
        }
    }

    protected function hasOwnChanges(Entity $entity): bool
    {
        $fieldManager = $this->container->get('fieldManager');

        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $field => $defs) {
            if (empty($defs['type']) || !empty($defs['supertypeField']) || $field === '_meta') {
                continue;
            }

            foreach ($fieldManager->getActualAttributeList($this->entityType, $field) as $attribute) {
                if ($entity->has($attribute) && $entity->isAttributeChanged($attribute)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function saveSupertypeRecord(Entity $entity, array $options): Entity
    {
        $repository = $this->getEntityManager()->getRepository($this->getSupertypeName());

        if ($entity->isNew()) {
            $supertypeRecord = $repository->get();
            $supertypeRecord->set('type', $this->getTypeOption());
            if ($entity->has('id')) {
                $supertypeRecord->set('id', $entity->get('id'));
            }
        } else {
            $supertypeRecord = $repository->get($entity->get('id'));
            if (empty($supertypeRecord)) {
                throw new NotFound($this->translateException('supertypeRecordIsNotFound'));
            }
        }

        foreach ($this->getSupertypeAttributes($entity) as $attribute) {
            if ($entity->has($attribute) && ($entity->isNew() || $entity->isAttributeChanged($attribute))) {
                $supertypeRecord->set($attribute, $entity->get($attribute));
            }
        }

        foreach ($this->getSupertypeLinkMultipleAttributes() as $attribute) {
            if ($entity->has($attribute)) {
                $supertypeRecord->set($attribute, $entity->get($attribute));
            }
        }

        foreach ($this->getSupertypeNotStorableAttributes($supertypeRecord) as $attribute) {
            if ($entity->has($attribute) && ($entity->isNew() || $entity->isAttributeChanged($attribute))) {
                $supertypeRecord->set($attribute, $entity->get($attribute));
            }
        }

        $this->attachSubtypeFields($entity, $supertypeRecord);

        $this->getEntityManager()->saveEntity($supertypeRecord, array_merge($options, [
            'skipAfterSave'           => true,
            'keepNew'                 => true,
            'skipUpdateFetchedValues' => true,
        ]));

        $entity->set('id', $supertypeRecord->get('id'));

        return $supertypeRecord;
    }

    protected function attachSubtypeFields(Entity $entity, Entity $supertypeRecord): void
    {
        $supertypeRecord->subtypeName = $this->entityType;

        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $field => $defs) {
            if (empty($defs['type']) || !empty($defs['supertypeField']) || $field === '_meta') {
                continue;
            }

            if (in_array($defs['type'], ['link', 'linkMultiple'], true) && empty($defs['entity'])) {
                $defs['entity'] = $this->getMetadata()->get(['entityDefs', $this->entityType, 'links', $field, 'entity']);
            }

            $supertypeRecord->entityDefs['fields'][$field] = $defs;
        }

        foreach ($entity->getAttributes() as $attribute => $defs) {
            if (isset($supertypeRecord->fields[$attribute]) || $attribute === 'id') {
                continue;
            }

            $supertypeRecord->fields[$attribute] = array_merge($defs, ['notStorable' => true]);

            if ($entity->hasFetched($attribute)) {
                $supertypeRecord->setFetched($attribute, $entity->getFetched($attribute));
            }
            if ($entity->has($attribute)) {
                $supertypeRecord->set($attribute, $entity->get($attribute));
            }
        }
    }

    protected function populateFromSupertypeRecord(Entity $entity, Entity $supertypeRecord): void
    {
        foreach ($this->getSupertypeAttributes($entity) as $attribute) {
            if ($supertypeRecord->has($attribute)) {
                $entity->set($attribute, $supertypeRecord->get($attribute));
            }
        }
        $entity->set('type', $supertypeRecord->get('type'));
    }
}
