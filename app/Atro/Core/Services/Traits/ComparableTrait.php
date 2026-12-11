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
 * requested relation, its linked records and its relation records. The relation of all the records of an entity is
 * read with a single query, and the linked records of all of them with another one.
 */
trait ComparableTrait
{
    public const COMPARE_MAX_RECORDS = 10;

    /**
     * Number of relation records, for all the compared records together, a relation can have to be compared.
     */
    public const COMPARE_MAX_LINKED_RECORDS = 500;

    /**
     * Returns the data of each of the records, in the given order, see getCompareRecords().
     * The records must belong to the same primary entity: the records of an entity and the ones of its derivatives
     * (change requests, contributors) can be compared with each other.
     */
    public function getCompareData(array $records, array $links = []): array
    {
        if (empty($records)) {
            throw new BadRequest('The records to compare are required.');
        }

        if (count($records) > self::COMPARE_MAX_RECORDS) {
            throw new BadRequest(sprintf($this->container->get('language')->translate('weCannotCompareMoreThan', 'labels', 'Global'), self::COMPARE_MAX_RECORDS));
        }

        $items        = [];
        $primaryNames = [];
        foreach (array_values($records) as $key => $item) {
            $entityName = (string)($item['entityName'] ?? '');
            $id         = (string)($item['id'] ?? '');

            if ($entityName === '' || $id === '') {
                throw new BadRequest('The entity name and the id of the records to compare are required.');
            }

            $scopeDefs = $this->getMetadata()->get(['scopes', $entityName]);
            if (empty($scopeDefs)) {
                throw new BadRequest("The entity '$entityName' does not exist.");
            }

            $primaryNames[$this->getComparePrimaryEntityName($entityName)] = true;

            $items[$key] = ['entityName' => $entityName, 'id' => $id, 'versionId' => isset($item['versionId']) ? (string)$item['versionId'] : null];
        }

        if (count($primaryNames) > 1) {
            throw new BadRequest('The records to compare must belong to the same entity.');
        }

        $groups = [];
        foreach ($items as $key => $item) {
            $groups[$item['entityName']][$key] = $item;
        }

        // the linked records that are already loaded for one of the records are not loaded again for the others
        $cache = new \ArrayObject();

        $list = [];
        foreach ($groups as $entityName => $group) {
            $service = $this->getServiceFactory()->create($entityName);
            if (!$service instanceof \Atro\Core\Services\Interfaces\ComparableInterface) {
                throw new BadRequest("The records of '$entityName' cannot be compared.");
            }

            foreach ($service->getCompareRecords($group, $links, $cache) as $key => $data) {
                $list[$key] = array_merge($items[$key], $data);
            }
        }
        ksort($list);

        return ['list' => array_values($list)];
    }

    /**
     * Returns the data of the records of this entity, by the keys of the given items ({entityName, id, versionId}):
     * the record ("record") and the data of its relations ("meta.relationships.<link>"):
     * - "list": the records linked with the record
     * - "relationList": the records of the relation between the record and the linked records
     * - "total": the number of the linked records, "tooMany" is true when the relation of the compared records has too many
     *   records to be compared: the lists are empty then and the total is -1
     * - "relatedRecords": for a derivative related to derivatives, their ids with their "masterRecordId"; "list" holds then
     *   the master records of the related derivatives
     * With a version id the record, the linked records and the relation records are the ones of the version.
     * A relation that cannot be compared, that the user cannot read or that cannot be loaded is left out.
     */
    public function getCompareRecords(array $items, array $links = [], ?\ArrayObject $cache = null): array
    {
        $cache ??= new \ArrayObject();

        $records = [];
        foreach ($items as $key => $item) {
            // the record is read as the user does
            $entity = $this->readEntity($item['id']);
            if (empty($entity)) {
                throw new NotFound();
            }

            $version = null;
            if (!empty($item['versionId'])) {
                $version = $this->dispatchEvent('getCompareVersion', new Event(['id' => $item['id'], 'versionId' => $item['versionId'], 'service' => $this, 'version' => null]))->getArgument('version');
                if (!is_array($version)) {
                    throw new BadRequest("The versions of '{$this->entityType}' cannot be compared.");
                }
            }

            $records[$key] = [
                'id'            => $item['id'],
                'version'       => $version,
                'record'        => $version['record'] ?? $entity->getValueMap(),
                'relationships' => [],
            ];
        }

        foreach (array_unique($links) as $link) {
            try {
                $data = $this->getCompareLinkData((string)$link, $records, $cache);
            } catch (\Throwable $e) {
                // a relation that cannot be loaded does not prevent the comparison of the others
                $GLOBALS['log']->error("Loading the relation '$link' of {$this->entityType} for the comparison failed: " . $e->getMessage());
                $data = null;
            }

            foreach ($data ?? [] as $key => $linkData) {
                $records[$key]['relationships'][$link] = $linkData;
            }
        }

        return array_map(fn(array $record) => ['record' => $record['record'], 'meta' => ['relationships' => $record['relationships']]], $records);
    }

    /**
     * The data of the relation for all the records: null when the relation cannot be compared, otherwise the data by the
     * keys of the records.
     */
    protected function getCompareLinkData(string $link, array $records, \ArrayObject $cache): ?array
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

        $foreignScope  = $defs['entity'];
        $relationScope = ucfirst($defs['relationName']);

        foreach ([$foreignScope, $relationScope] as $scope) {
            if (!$this->getServiceFactory()->checkExists($scope) || !$this->getAcl()->check($scope, 'read')) {
                return null;
            }
        }

        $modelColumn  = $this->getCompareModelRelationColumn($defs);
        $linkedColumn = $this->getCompareLinkedRelationColumn($defs, $foreignScope);

        // the relation records of the current records are read with a single query: a relation without records costs one
        // light query, whatever the number of records
        $liveIds = [];
        foreach ($records as $key => $record) {
            if ($record['version'] === null) {
                $liveIds[$key] = $record['id'];
            }
        }

        $relationByRecord = [];
        if (!empty($liveIds)) {
            $found = $this->findCompareRecords($relationScope, [['type' => 'in', 'attribute' => $modelColumn, 'value' => array_values($liveIds)]], self::COMPARE_MAX_LINKED_RECORDS);

            if ($found['exceeded']) {
                $result = [];
                foreach ($records as $key => $record) {
                    $result[$key] = ['total' => -1, 'tooMany' => true, 'list' => [], 'relationList' => []];
                }

                return $result;
            }

            foreach ($found['list'] as $row) {
                $relationByRecord[$row->$modelColumn][] = $row;
            }
        }

        $relationList = [];
        $linkedIds    = [];
        foreach ($records as $key => $record) {
            if ($record['version'] !== null) {
                $snapshot            = $record['version']['relationships'][$link] ?? [];
                $relationList[$key]  = array_values($snapshot['relationships'] ?? []);
                $linkedIds[$key]     = array_values(array_unique(array_filter($snapshot['ids'] ?? [])));
            } else {
                $relationList[$key] = $relationByRecord[$record['id']] ?? [];
                $linkedIds[$key]    = array_values(array_unique(array_filter(array_map(fn($row) => $row->$linkedColumn ?? null, $relationList[$key]))));
            }
        }

        // the linked records of all the records are read with a single query
        $linked = $this->getCompareLinkedRecords($foreignScope, array_merge(...array_values($linkedIds)), $cache);

        $result = [];
        foreach ($records as $key => $record) {
            $result[$key] = [
                'total'        => count($linkedIds[$key]),
                'tooMany'      => false,
                'list'         => $this->pickCompareRecords($linked, $linkedIds[$key]),
                'relationList' => $relationList[$key],
            ];
        }

        // the derivatives related to derivatives stand for their master records
        $scopeDefs = $this->getMetadata()->get(['scopes', $this->entityType]) ?? [];
        if ($this->isCompareDerivative($scopeDefs) && $foreignScope === $this->entityType) {
            $masterIds = [];
            foreach ($records as $key => $record) {
                if ($record['version'] !== null) {
                    continue;
                }

                $result[$key]['relatedRecords'] = array_map(fn($row) => ['id' => $row->id, 'masterRecordId' => $row->masterRecordId ?? null], $result[$key]['list']);
                $masterIds[$key]                = array_values(array_unique(array_filter(array_column($result[$key]['relatedRecords'], 'masterRecordId'))));
            }

            $masters = $this->getCompareLinkedRecords($scopeDefs['primaryEntityId'], array_merge([], ...array_values($masterIds)), $cache);
            foreach ($masterIds as $key => $ids) {
                $result[$key]['list'] = $this->pickCompareRecords($masters, $ids);
            }
        }

        return $result;
    }

    /**
     * The records with the given ids, sorted by id, among the loaded ones.
     */
    protected function pickCompareRecords(array $loaded, array $ids): array
    {
        $result = [];
        foreach ($ids as $id) {
            if (!empty($loaded[$id])) {
                $result[] = $loaded[$id];
            }
        }
        usort($result, fn($a, $b) => strcmp((string)$a->id, (string)$b->id));

        return $result;
    }

    /**
     * The records of the scope with the given ids that the user can read, by id. A record is read once for the whole
     * comparison.
     */
    protected function getCompareLinkedRecords(string $scope, array $ids, \ArrayObject $cache): array
    {
        $loaded = $cache[$scope] ?? [];

        $missing = array_values(array_diff(array_unique($ids), array_keys($loaded)));
        foreach (array_chunk($missing, self::COMPARE_MAX_LINKED_RECORDS) as $chunk) {
            $found = $this->findCompareRecords($scope, [['type' => 'in', 'attribute' => 'id', 'value' => $chunk]], count($chunk));
            foreach ($found['list'] as $record) {
                $loaded[$record->id] = $record;
            }
            // an id that cannot be read is not asked again
            foreach ($chunk as $missingId) {
                $loaded[$missingId] ??= null;
            }
        }
        $cache[$scope] = $loaded;

        return $loaded;
    }

    /**
     * At most $maxSize records of the scope that the user can read, without counting them: "exceeded" tells that there are more.
     */
    protected function findCompareRecords(string $scope, array $where, int $maxSize): array
    {
        $result = $this->getServiceFactory()->create($scope)->findEntities([
            'where'        => $where,
            'offset'       => 0,
            'maxSize'      => $maxSize,
            'asc'          => true,
            'disableCount' => true,
        ]);

        return ['exceeded' => ($result['total'] ?? 0) === -1, 'list' => $result['collection']->getValueMapList()];
    }

    /**
     * Name of the entity the records of the scope belong to: a derivative belongs to the entity it derives from.
     */
    protected function getComparePrimaryEntityName(string $entityName): string
    {
        $scopeDefs = $this->getMetadata()->get(['scopes', $entityName]) ?? [];

        return $this->isCompareDerivative($scopeDefs) ? $scopeDefs['primaryEntityId'] : $entityName;
    }

    protected function isCompareDerivative(array $scopeDefs): bool
    {
        return !empty($scopeDefs['primaryEntityId']) && in_array($scopeDefs['role'] ?? null, ['changeRequest', 'contributor'], true);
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
