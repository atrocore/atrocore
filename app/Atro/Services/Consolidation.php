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

namespace Atro\Services;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Error;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotModified;
use Atro\Core\ExpressionLanguage\Compiled\CompiledConsolidationSkipCondition;
use Atro\Core\ExpressionLanguage\Compiled\ConsolidationSkipConditionContext;
use Atro\Core\Templates\Services\Base;
use Atro\Core\Twig\Twig;
use Atro\Entities\User;
use Atro\Repositories\Consolidation as ConsolidationRepository;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;

class Consolidation extends Base
{
    public const string GROUPING_BY_MATCHING = 'byMatching';

    public const string GROUPING_BY_KEY = 'byKey';

    private const int KEY_GROUPS_PAGE_SIZE = 500;

    public function putAclMeta(Entity $entity): void
    {
        parent::putAclMeta($entity);

        $entity->setAvailableAction('consolidateByKey', $this->isKeyGrouping($entity) && $this->getAcl()->check($entity, 'edit'));
    }

    public function isKeyGrouping(Entity $consolidation): bool
    {
        return $consolidation->get('grouping') === self::GROUPING_BY_KEY;
    }

    public function isRelationEntity(string $entityName): bool
    {
        return $this->getMetadata()->get(['scopes', $entityName, 'type']) === 'Relation';
    }

    public function getGroupingOptions(string $entityName): array
    {
        $options = [self::GROUPING_BY_MATCHING];
        if ($this->isRelationEntity($entityName)) {
            $options[] = self::GROUPING_BY_KEY;
        }

        $result = [];
        foreach ($options as $option) {
            $result[] = [
                'id'   => $option,
                'name' => $this->getLanguage()->translateOption($option, 'grouping', 'Consolidation'),
            ];
        }

        return $result;
    }

    public function getKeyFields(string $masterEntityName): array
    {
        $fields = [];
        foreach ($this->getMetadata()->get(['entityDefs', $masterEntityName, 'fields'], []) as $name => $defs) {
            if (($defs['type'] ?? null) === 'link' && !empty($defs['relationField'])) {
                $fields[] = $name;
            }
        }

        return $fields;
    }

    public function consolidateByKeyForContributor(Entity $contributor): void
    {
        $masterEntity  = (string)$this->getMetadata()->get(['scopes', $contributor->getEntityName(), 'primaryEntityId']);
        $consolidation = $this->getRepository()->getByEntityName($masterEntity);

        if (empty($consolidation) || !$this->isKeyGrouping($consolidation) || empty($consolidation->get('consolidateAutomatically'))) {
            return;
        }

        $keyFields = $this->getKeyFields($masterEntity);

        $keyChanged = $contributor->isNew();
        foreach ($keyFields as $field) {
            $keyChanged = $keyChanged || $contributor->isAttributeChanged($field . 'Id');
        }

        if (!$keyChanged) {
            return;
        }

        $this->releaseFromMaster($consolidation, $contributor, $keyFields);

        $keyValues = $this->getKeyValues($contributor, $keyFields);
        if ($keyValues !== null) {
            $this->consolidateKeyGroup($consolidation, $keyValues);
        }
    }

    public function consolidateKeyGroup(Entity $consolidation, array $keyValues): ?Entity
    {
        $masterEntity          = (string)$consolidation->get('entityId');
        $contributorEntityName = (string)$this->getRepository()->getContributorEntityName($masterEntity);

        $where = [];
        foreach ($keyValues as $field => $value) {
            $where[$field . 'Id'] = $value;
        }

        $candidates = new EntityCollection([], $contributorEntityName);
        foreach ($this->getEntityManager()->getRepository($contributorEntityName)->where($where)->find() as $contributor) {
            $candidates->append($contributor);
        }

        $candidates = $this->filterSkippedCandidates($consolidation, $candidates, null);
        if (count($candidates) === 0) {
            return null;
        }

        $master = $this->getEntityManager()->getRepository($masterEntity)->where($where)->findOne();

        if (empty($master)) {
            $master = $this->createMasterRecord($candidates);
        } else {
            $this->updateMasterRecord($master, $candidates);
        }

        if (empty($master)) {
            return null;
        }

        foreach ($candidates as $contributor) {
            if ($contributor->get('masterRecordId') === $master->get('id')) {
                continue;
            }

            $contributor->set('masterRecordId', $master->get('id'));
            $this->getEntityManager()->saveEntity($contributor, ['skipUpdateMasterRecord' => true]);
        }

        return $master;
    }

    public function consolidateAllByKey(Entity $consolidation): int
    {
        if (!$this->isKeyGrouping($consolidation)) {
            throw new BadRequest($this->translate('groupingByKeyRequired', 'exceptions', 'Consolidation'));
        }

        $keyFields = $this->getKeyFields((string)$consolidation->get('entityId'));

        $count  = 0;
        $offset = 0;
        do {
            $groups = $this->getRepository()->getKeyGroupsPage($consolidation, $keyFields, $offset, self::KEY_GROUPS_PAGE_SIZE);
            foreach ($groups as $keyValues) {
                if (!empty($this->consolidateKeyGroup($consolidation, $keyValues))) {
                    $count++;
                }
            }
            $offset += self::KEY_GROUPS_PAGE_SIZE;
        } while (count($groups) === self::KEY_GROUPS_PAGE_SIZE);

        return $count;
    }

    public function consolidateByKeyViaJob(Entity $consolidation): string
    {
        if (!$this->getAcl()->check($consolidation, 'edit')) {
            throw new Forbidden();
        }

        if (!$this->isKeyGrouping($consolidation)) {
            throw new BadRequest($this->translate('groupingByKeyRequired', 'exceptions', 'Consolidation'));
        }

        $job = $this->getEntityManager()->getEntity('Job');
        $job->set([
            'name'        => 'Consolidate by key [' . $consolidation->get('entityId') . ']',
            'type'        => 'ConsolidateByKey',
            'status'      => 'Pending',
            'priority'    => 100,
            'ownerUserId' => $this->getUser()->id,
            'executeTime' => (new \DateTime())->format('Y-m-d H:i:s'),
            'payload'     => ['consolidationId' => $consolidation->get('id')],
        ]);
        $this->getEntityManager()->saveEntity($job);

        return (string)$job->get('id');
    }

    protected function getKeyValues(Entity $contributor, array $keyFields): ?array
    {
        $keyValues = [];
        foreach ($keyFields as $field) {
            $value = $contributor->get($field . 'Id');
            if (empty($value)) {
                return null;
            }
            $keyValues[$field] = $value;
        }

        return empty($keyValues) ? null : $keyValues;
    }

    protected function releaseFromMaster(Entity $consolidation, Entity $contributor, array $keyFields): void
    {
        $masterId = $contributor->get('masterRecordId');
        if (empty($masterId)) {
            return;
        }

        $masterEntity = (string)$consolidation->get('entityId');
        $master       = $this->getEntityManager()->getEntity($masterEntity, $masterId);
        if (empty($master)) {
            return;
        }

        $keyValues = $this->getKeyValues($contributor, $keyFields);
        $sameKey   = $keyValues !== null;
        foreach ($keyValues ?? [] as $field => $value) {
            $sameKey = $sameKey && $master->get($field . 'Id') === $value;
        }

        if ($sameKey) {
            return;
        }

        $contributor->set('masterRecordId', null);
        $this->getEntityManager()->saveEntity($contributor, ['skipUpdateMasterRecord' => true]);

        $remaining = $this->getEntityManager()->getRepository($contributor->getEntityName())->where(['masterRecordId' => $masterId])->count();
        if ($remaining === 0 && !empty($consolidation->get('deleteInvalidMastersAutomatically'))) {
            $this->getEntityManager()->removeEntity($master);
        } elseif ($remaining > 0) {
            $this->refreshMasterRecord($master);
        }
    }

    public function updateMasterForContributor(Entity $contributor): bool
    {
        $master = $contributor->get('masterRecord');

        if (empty($master)) {
            throw new Forbidden();
        }

        return $this->updateMasterRecord($master, new EntityCollection([$contributor], $contributor->getEntityName()));
    }

    public function refreshMasterRecord(Entity $master): bool
    {
        $consolidation = $this->getRepository()->getByEntityName($master->getEntityName());
        if (empty($consolidation) || empty($consolidation->get('updateMasterAutomatically'))) {
            return false;
        }

        $contributorEntityName = (string)$this->getRepository()->getContributorEntityName($master->getEntityName());

        return $this->updateMasterRecord($master, new EntityCollection([], $contributorEntityName));
    }

    public function updateMasterRecord(Entity $master, EntityCollection $candidates): bool
    {
        if (!$this->getAcl()->check($master->getEntityName(), 'edit')) {
            throw new Forbidden();
        }

        $consolidation = $this->getConsolidation($master->getEntityName());

        $payload = $this->buildMasterRecordPayload($consolidation, $candidates, $master, (string)$consolidation->get('consolidationScript'));

        if ($payload === null) {
            return false;
        }

        $this->executeAsMergeUser($consolidation, function () use ($payload, $master) {
            try {
                $this->getRecordService($master->getEntityName())->updateEntity($master->get('id'), json_decode(json_encode($payload)));
            } catch (NotModified) {
            }
        });

        return true;
    }

    public function createMasterRecord(EntityCollection $candidates): ?Entity
    {
        $masterEntity = $this->getMetadata()->get(['scopes', $candidates->getEntityName(), 'primaryEntityId']);

        if (empty($masterEntity) || !$this->getAcl()->check($masterEntity, 'create')) {
            throw new Forbidden();
        }

        $consolidation = $this->getConsolidation($masterEntity);

        $payload = $this->buildMasterRecordPayload($consolidation, $candidates, null, (string)$consolidation->get('consolidationScript'));

        if ($payload === null) {
            return null;
        }

        $id = null;

        $this->executeAsMergeUser($consolidation, function () use ($payload, $masterEntity, &$id) {
            $id = $this->getRecordService($masterEntity)->createEntity(json_decode(json_encode($payload)));
        });

        if (empty($id)) {
            return null;
        }

        return $this->getEntityManager()->getEntity($masterEntity, $id);
    }

    public function buildMasterRecordPayload(Entity $consolidation, EntityCollection $candidates, ?Entity $master, string $consolidationScript): ?array
    {
        $isKeyGrouping = $this->isKeyGrouping($consolidation);
        $useScript     = !$isKeyGrouping || !empty($consolidation->get('useConsolidationScript'));

        if ($useScript && empty($consolidationScript)) {
            throw new BadRequest($this->translate('consolidationScriptIsMissing', 'exceptions', 'Consolidation'));
        }

        $contributorEntityName = $candidates->getEntityName();

        $filteredCandidates = $this->filterSkippedCandidates($consolidation, $candidates, $master);
        if (count($candidates) > 0 && count($filteredCandidates) === 0) {
            return null;
        }

        $candidates = $filteredCandidates;

        $masterRecordData = [];

        if ($useScript) {
            $templateData = [
                'candidates'   => $candidates,
                'contributors' => $master !== null
                    ? $master->get("derived{$contributorEntityName}Records", ['noCache' => true])
                    : new EntityCollection([], $contributorEntityName),
                'masterRecord' => $master,
            ];

            $res = $this->getTwig()->renderTemplate($consolidationScript, $templateData);
            $masterRecordData = json_decode((string)$res, true);

            if (!is_array($masterRecordData)) {
                throw new BadRequest(sprintf($this->translate('consolidationScriptIsNotValid', 'exceptions', 'Consolidation'), $res));
            }
        }

        if ($isKeyGrouping && count($candidates) > 0) {
            $masterRecordData = array_merge($masterRecordData, $this->buildKeyPayload($consolidation, $candidates));
        }

        return $masterRecordData;
    }

    protected function buildKeyPayload(Entity $consolidation, EntityCollection $candidates): array
    {
        $first = $candidates[0];

        $payload = [];
        foreach ($this->getKeyFields((string)$consolidation->get('entityId')) as $field) {
            $payload[$field . 'Id'] = $first->get($field . 'Id');
        }

        return $payload;
    }

    public function filterSkippedCandidates(Entity $consolidation, EntityCollection $candidates, ?Entity $master): EntityCollection
    {
        $skipUnresolvedLinks = !empty($consolidation->get('skipUnresolvedLinks')) || $this->isKeyGrouping($consolidation);

        if (empty($consolidation->get('skipCondition')) && !$skipUnresolvedLinks) {
            return $candidates;
        }

        $skipCondition = null;
        if (!empty($consolidation->get('skipCondition'))) {
            $className = ConsolidationRepository::getCompiledSkipConditionClassName($consolidation);
            if (!is_a($className, CompiledConsolidationSkipCondition::class, true)) {
                throw new Error("'$className' must be an instance of " . CompiledConsolidationSkipCondition::class);
            }

            $skipCondition = $this->container->get($className);
        }

        $linkResolutionService = $skipUnresolvedLinks ? $this->getRecordService('LinkResolution') : null;

        $filteredCandidates = new EntityCollection([], $candidates->getEntityName());
        foreach ($candidates as $candidate) {
            if ($linkResolutionService !== null && $linkResolutionService->hasUnresolvedLinks($candidate)) {
                continue;
            }

            try {
                $skipped = $skipCondition !== null && $skipCondition->eval(new ConsolidationSkipConditionContext($candidate, $master));
            } catch (\Throwable $e) {
                throw new BadRequest(sprintf($this->translate('skipConditionFailed', 'exceptions', 'Consolidation'), $e->getMessage()));
            }

            if (!$skipped) {
                $filteredCandidates->append($candidate);
            }
        }

        return $filteredCandidates;
    }

    public function findCandidates(Entity $cluster, ?Entity $master): EntityCollection
    {
        $contributorEntityName = (string)$this->getRepository()->getContributorEntityName((string)$cluster->get('masterEntity'));

        $candidates = new EntityCollection([], $contributorEntityName);

        $clusterItems = $this->getEntityManager()->getRepository('ClusterItem')
            ->where(['clusterId' => $cluster->get('id'), 'entityName' => $contributorEntityName])
            ->find();

        foreach ($clusterItems as $clusterItem) {
            $record = $this->getEntityManager()->getEntity($contributorEntityName, $clusterItem->get('entityId'));
            if (empty($record)) {
                continue;
            }

            if ($master !== null && $record->get('masterRecordId') === $master->get('id')) {
                continue;
            }

            $candidates->append($record);
        }

        return $candidates;
    }

    public function buildMasterRecordPayloadForCluster(Entity $cluster, ?string $consolidationScript = null): ?array
    {
        $masterEntityName = (string)$cluster->get('masterEntity');

        if (!$this->getAcl()->check($masterEntityName, 'read')) {
            throw new Forbidden();
        }

        $consolidation = $this->getConsolidation($masterEntityName);
        if ($consolidationScript === null) {
            $consolidationScript = (string)$consolidation->get('consolidationScript');
        }

        $master = $cluster->get('goldenRecord');

        $candidates = $this->findCandidates($cluster, $master);
        if (count($candidates) > 0) {
            return $this->buildMasterRecordPayload($consolidation, $candidates, $master, $consolidationScript);
        }

        $contributorEntityName = (string)$this->getRepository()->getContributorEntityName($masterEntityName);

        $contributor = null;
        foreach ($this->getEntityManager()->getRepository('ClusterItem')->where(['clusterId' => $cluster->get('id'), 'entityName' => $contributorEntityName])->find() as $clusterItem) {
            $contributor = $this->getEntityManager()->getEntity($contributorEntityName, $clusterItem->get('entityId')) ?? $contributor;
        }

        if (empty($contributor)) {
            throw new BadRequest($this->translate('noClusterItemsToPreview', 'exceptions', 'Cluster'));
        }

        return $this->buildMasterRecordPayload($consolidation, new EntityCollection([$contributor], $contributorEntityName), $master, $consolidationScript);
    }

    public function getConsolidation(string $masterEntityName): Entity
    {
        $consolidation = $this->getRepository()->getByEntityName($masterEntityName);
        if (empty($consolidation)) {
            throw new BadRequest("Consolidation for entity {$masterEntityName} not found.");
        }

        return $consolidation;
    }

    private function executeAsMergeUser(Entity $consolidation, $callback): void
    {
        if ($consolidation->get('executeConsolidationAs') === 'system') {
            $executeAsUser = $this->getEntityManager()->getRepository('User')->getGlobalSystemUser();
        } else {
            $executeAsUser = $this->container->get('user')->getSystemUser();
        }

        $currentUser = $this->container->get('user');

        $userChanged = $currentUser !== $executeAsUser;

        if ($userChanged) {
            $this->auth($executeAsUser);
        }

        $callback();

        if ($userChanged) {
            $this->auth($currentUser);
        }
    }

    protected function auth(User $user): void
    {
        if ($user->isSystemUser()) {
            $user->set('ipAddress', $_SERVER['REMOTE_ADDR'] ?? null);
        }

        $this->getEntityManager()->setUser($user);
        $this->container->get(\Atro\Core\UserContext::class)->set($user);
    }

    protected function translate(string $label, string $category = 'labels', string $scope = 'Global'): string
    {
        return $this->container->get('language')->translate($label, $category, $scope);
    }

    protected function getTwig(): Twig
    {
        return $this->container->get('twig');
    }
}
