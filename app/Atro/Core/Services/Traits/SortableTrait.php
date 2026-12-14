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

namespace Atro\Core\Services\Traits;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotFound;
use Espo\ORM\Entity;
use Espo\ORM\IEntity;

trait SortableTrait
{
    public function updateRelationSortOrder(string $id, string $link, array $ids, int $offset = 0): bool
    {
        $sortField = $this->getRelationSortField($link);
        if ($sortField === null) {
            throw new BadRequest("The relation '$link' cannot be sorted.");
        }

        $entity = $this->getRepository()->get($id);
        if (empty($entity)) {
            throw new NotFound();
        }

        if (!$this->getAcl()->check($entity, 'edit')) {
            throw new Forbidden();
        }

        $this->applySortOrder($this->getRelationSortRecords($entity, $link, $sortField), $sortField, $ids, $offset);

        return true;
    }

    public function updateSortOrder(array $ids, int $offset = 0): bool
    {
        $sortField = $this->getSortField();
        if ($sortField === null) {
            throw new BadRequest("The records of '{$this->getEntityType()}' cannot be sorted.");
        }

        if (!$this->getAcl()->check($this->getEntityType(), 'edit')) {
            throw new Forbidden();
        }

        $records = [];
        foreach ($this->getRepository()->order($sortField)->find() as $record) {
            $records[$record->get('id')] = $record;
        }

        $this->applySortOrder($records, $sortField, $ids, $offset);

        return true;
    }

    protected function getSortField(): ?string
    {
        return $this->getMetadata()->get(['entityDefs', $this->getEntityType(), 'collection', 'sortField']);
    }

    /** @param Entity[] $records */
    protected function applySortOrder(array $records, string $sortField, array $ids, int $offset): void
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if (!empty(array_diff($ids, array_keys($records)))) {
            throw new BadRequest('Some of the records to sort do not exist.');
        }

        $sortedIds = array_values(array_diff(array_keys($records), $ids));
        array_splice($sortedIds, max(0, $offset), 0, $ids);

        foreach ($sortedIds as $k => $id) {
            $record = $records[$id];
            $sortOrder = ($k + 1) * 10;
            if ($record->get($sortField) === $sortOrder) {
                continue;
            }

            $record->set($sortField, $sortOrder);
            $this->getEntityManager()->saveEntity($record);
        }
    }

    /** @return Entity[] */
    protected function getRelationSortRecords(Entity $entity, string $link, string $sortField): array
    {
        switch ($entity->getRelationType($link)) {
            case IEntity::MANY_MANY:
                [$nearKey, $distantKey] = $entity->getRelationParam($link, 'midKeys');

                $where = array_merge(
                    $entity->getRelationParam($link, 'conditions') ?? [],
                    [$nearKey => $entity->get($entity->getRelationParam($link, 'key') ?? 'id')]
                );

                $collection = $this->getEntityManager()
                    ->getRepository(ucfirst($entity->getRelationParam($link, 'relationName')))
                    ->where($where)
                    ->order($sortField)
                    ->find();
                break;
            case IEntity::HAS_MANY:
                $distantKey = 'id';
                $foreignKey = $entity->getRelationParam($link, 'foreignKey') ?? $entity->getRelationParam($link, 'foreign') . 'Id';
                $collection = $this->getEntityManager()
                    ->getRepository($entity->getRelationParam($link, 'entity'))
                    ->where([$foreignKey => $entity->get('id')])
                    ->order($sortField)
                    ->find();
                break;
            default:
                throw new BadRequest("The relation '$link' cannot be sorted.");
        }

        $records = [];
        foreach ($collection as $record) {
            $records[(string)$record->get($distantKey)] = $record;
        }

        return $records;
    }
}
