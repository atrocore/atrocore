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

use Atro\Core\EventManager\Event;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\NotFound;

/**
 * The data the comparison of records needs, so it does not request them one by one: each compared record with, for every
 * requested relation, its linked records and its relation records.
 */
trait ComparableTrait
{
    public const COMPARE_MAX_RECORDS = 10;

    public const COMPARE_MAX_LINKED_RECORDS = 500;

    /**
     * Returns the data of each of the records, in the given order, see getCompareRecord().
     */
    public function getCompareData(array $records, array $links = []): array
    {
        if (empty($records)) {
            throw new BadRequest('The records to compare are required.');
        }

        if (count($records) > self::COMPARE_MAX_RECORDS) {
            throw new BadRequest(sprintf($this->container->get('language')->translate('weCannotCompareMoreThan', 'labels', 'Global'), self::COMPARE_MAX_RECORDS));
        }

        // the linked records that are already loaded for one of the records are not loaded again for the others
        $cache = new \ArrayObject();

        $list = [];
        foreach ($records as $item) {
            $entityName = (string)($item['entityName'] ?? '');
            $id         = (string)($item['id'] ?? '');
            $versionId  = isset($item['versionId']) ? (string)$item['versionId'] : null;

            if ($entityName === '' || $id === '') {
                throw new BadRequest('The entity name and the id of the records to compare are required.');
            }

            $service = $this->getServiceFactory()->create($entityName);
            if (!$service instanceof \Atro\Core\Services\Interfaces\ComparableInterface) {
                throw new BadRequest("The records of '$entityName' cannot be compared.");
            }

            $list[] = array_merge(['entityName' => $entityName, 'id' => $id, 'versionId' => $versionId], $service->getCompareRecord($id, $links, $versionId, $cache));
        }

        return ['list' => $list];
    }

    /**
     * Returns the record ("record") and the data of its relations ("meta.relationships.<link>"):
     * - "list": the records linked with the record
     * - "relationList": the records of the relation between the record and the linked records
     * - "total": the number of the linked records, "tooMany" is true when they are too many to be compared and the lists are empty
     * - "relatedRecords": for a change request related to change requests, their ids with their "masterRecordId"; "list" holds then
     *   the master records of the related change requests
     * With a version id the record, the linked records and the relation records are the ones of the version.
     * A relation that cannot be compared, that the user cannot read or that cannot be loaded is left out.
     */
    public function getCompareRecord(string $id, array $links = [], ?string $versionId = null, ?\ArrayObject $cache = null): array
    {
        $cache ??= new \ArrayObject();

        // the record is read as the user does
        $entity = $this->readEntity($id);
        if (empty($entity)) {
            throw new NotFound();
        }

        $version = null;
        if ($versionId !== null) {
            $version = $this->dispatchEvent('getCompareVersion', new Event(['id' => $id, 'versionId' => $versionId, 'service' => $this, 'version' => null]))->getArgument('version');
            if (!is_array($version)) {
                throw new BadRequest("The versions of '{$this->entityType}' cannot be compared.");
            }
        }

        $relationships = [];
        foreach (array_unique($links) as $link) {
            try {
                $data = $this->getCompareLinkData($id, (string)$link, $version, $cache);
            } catch (\Throwable $e) {
                // a relation that cannot be loaded does not prevent the comparison of the others
                $GLOBALS['log']->error("Loading the relation '$link' of {$this->entityType} for the comparison failed: " . $e->getMessage());
                $data = null;
            }

            if ($data !== null) {
                $relationships[$link] = $data;
            }
        }

        return [
            'record' => $version['record'] ?? $entity->getValueMap(),
            'meta'   => ['relationships' => $relationships],
        ];
    }

    protected function getCompareLinkData(string $id, string $link, ?array $version, \ArrayObject $cache): ?array
    {
        $defs = $this->getMetadata()->get(['entityDefs', $this->entityType, 'links', $link]) ?? [];

        // only the many-to-many relations are compared
        $isAssociate = !empty($defs['isAssociateRelation']) && count($defs['midKeys'] ?? []) === 2;
        if (($defs['type'] ?? null) !== 'hasMany' || empty($defs['relationName']) || empty($defs['entity']) || (empty($defs['foreign']) && !$isAssociate)) {
            return null;
        }

        if (!empty($defs['disabled']) || !empty($defs['layoutRelationshipsDisabled'])) {
            return null;
        }

        $scopeDefs        = $this->getMetadata()->get(['scopes', $this->entityType]) ?? [];
        $isChangeRequest = ($scopeDefs['role'] ?? null) === 'changeRequest' && !empty($scopeDefs['primaryEntityId']);

        $foreignScope  = $defs['entity'];
        $relationScope = ucfirst($defs['relationName']);

        foreach ([$foreignScope, $relationScope] as $scope) {
            if (!$this->getServiceFactory()->checkExists($scope) || !$this->getAcl()->check($scope, 'read')) {
                return null;
            }
        }

        // the records of the relation are read first, they name the linked records: a relation without records costs
        // a single light query, the linked records are read by their ids
        if ($version !== null) {
            $snapshot     = $version['relationships'][$link] ?? [];
            $relationList = array_values($snapshot['relationships'] ?? []);
            $linkedIds    = array_values(array_unique(array_filter($snapshot['ids'] ?? [])));
            $total        = count($linkedIds);
        } else {
            $relation = $this->findCompareRecords($relationScope, [['type' => 'in', 'attribute' => $this->getCompareModelRelationColumn($defs), 'value' => [$id]]]);
            if ($relation['total'] > self::COMPARE_MAX_LINKED_RECORDS) {
                return ['total' => $relation['total'], 'tooMany' => true, 'list' => [], 'relationList' => []];
            }

            $relationList = $relation['list'];
            $column       = $this->getCompareLinkedRelationColumn($defs, $foreignScope);
            $linkedIds    = array_values(array_unique(array_filter(array_map(fn($row) => $row->$column ?? null, $relationList))));
            $total        = count($linkedIds);
        }

        $result = [
            'total'        => $total,
            'tooMany'      => false,
            'list'         => $this->getCompareLinkedRecords($foreignScope, $linkedIds, $cache),
            'relationList' => $relationList,
        ];

        // the change requests related to a change request stand for their master records
        if ($version === null && $isChangeRequest && $foreignScope === $this->entityType) {
            $result['relatedRecords'] = array_map(fn($row) => ['id' => $row->id, 'masterRecordId' => $row->masterRecordId ?? null], $result['list']);

            $masterIds      = array_values(array_unique(array_filter(array_column($result['relatedRecords'], 'masterRecordId'))));
            $result['list'] = $this->getCompareLinkedRecords($scopeDefs['primaryEntityId'], $masterIds, $cache);
        }

        return $result;
    }

    /**
     * The records of the scope with the given ids that the user can read, sorted by id. A record is read once for the
     * whole comparison.
     */
    protected function getCompareLinkedRecords(string $scope, array $ids, \ArrayObject $cache): array
    {
        $loaded = $cache[$scope] ?? [];

        $missing = array_values(array_diff($ids, array_keys($loaded)));
        foreach (array_chunk($missing, self::COMPARE_MAX_LINKED_RECORDS) as $chunk) {
            $found = $this->findCompareRecords($scope, [['type' => 'in', 'attribute' => 'id', 'value' => $chunk]]);
            foreach ($found['list'] as $record) {
                $loaded[$record->id] = $record;
            }
            // an id that cannot be read is not asked again
            foreach ($chunk as $missingId) {
                $loaded[$missingId] ??= null;
            }
        }
        $cache[$scope] = $loaded;

        $result = [];
        foreach ($ids as $linkedId) {
            if (!empty($loaded[$linkedId])) {
                $result[] = $loaded[$linkedId];
            }
        }
        usort($result, fn($a, $b) => strcmp((string)$a->id, (string)$b->id));

        return $result;
    }

    /**
     * The records of the scope that the user can read.
     */
    protected function findCompareRecords(string $scope, array $where): array
    {
        $result = $this->getServiceFactory()->create($scope)->findEntities([
            'where'   => $where,
            'offset'  => 0,
            'maxSize' => self::COMPARE_MAX_LINKED_RECORDS,
            'asc'     => true,
        ]);

        return ['total' => (int)($result['total'] ?? 0), 'list' => $result['collection']->getValueMapList()];
    }

    /**
     * The column of the relation records that holds the id of the linked record.
     */
    protected function getCompareLinkedRelationColumn(array $defs, string $foreignScope): string
    {
        $midKeys = $defs['midKeys'] ?? null;

        if (!empty($defs['isAssociateRelation'])) {
            return $midKeys[1];
        }

        if (is_array($midKeys) && count($midKeys) === 2) {
            return $midKeys[0];
        }

        return lcfirst($foreignScope) . 'Id';
    }

    /**
     * The column of the relation records that holds the id of the compared record.
     */
    protected function getCompareModelRelationColumn(array $defs): string
    {
        $midKeys = $defs['midKeys'] ?? null;

        if (!empty($defs['isAssociateRelation'])) {
            return $midKeys[0];
        }

        if (is_array($midKeys) && count($midKeys) === 2) {
            return $midKeys[1];
        }

        return lcfirst($this->entityType) . 'Id';
    }
}
