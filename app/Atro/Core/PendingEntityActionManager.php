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

namespace Atro\Core;

use Atro\Core\Exceptions\Error;
use Atro\Core\Exceptions\NotModified;
use Atro\Core\Services\AbstractRecordService;
use Atro\Core\Utils\IdGenerator;
use Atro\Core\Utils\Language;
use Atro\Entities\User;
use Atro\ORM\DB\RDB\Mapper;
use Atro\Repositories\ActionExecution as ActionExecutionRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\EntityManager;

class PendingEntityActionManager
{
    public const string TABLE = 'pending_entity_action';

    public const string FACTORY_JOB_TYPE = 'PendingEntityActionFactory';

    public const string EXECUTOR_JOB_TYPE = 'PendingEntityAction';

    public const int JOB_PRIORITY = 200;

    public const int MAX_ATTEMPTS = 3;

    protected const string NOT_EXECUTED = 'notExecuted';

    protected ?array $executingStep = null;

    protected array $executingRecords = [];

    protected array $systemUsers = [];

    public function __construct(private readonly Container $container)
    {
    }

    public function pushCreateEntity(string $entityName, mixed $data, ?string $parentId = null): string
    {
        return $this->push($entityName, null, 'createEntity', $data, $parentId);
    }

    public function pushUpdateEntity(string $entityName, string $entityId, mixed $data, ?string $parentId = null): string
    {
        return $this->push($entityName, $entityId, 'updateEntity', $data, $parentId);
    }

    public function pushDeleteEntity(string $entityName, string $entityId, ?string $parentId = null): string
    {
        return $this->push($entityName, $entityId, 'deleteEntity', null, $parentId);
    }

    public function pushLinkEntity(string $entityName, string $entityId, string $link, string $foreignId, ?string $parentId = null, bool $duplicateForeign = false): string
    {
        return $this->push($entityName, $entityId, 'linkEntity', ['link' => $link, 'foreignId' => $foreignId, 'duplicateForeign' => $duplicateForeign], $parentId);
    }

    public function pushUnlinkEntity(string $entityName, string $entityId, string $link, string $foreignId, ?string $parentId = null): string
    {
        return $this->push($entityName, $entityId, 'unlinkEntity', ['link' => $link, 'foreignId' => $foreignId], $parentId);
    }

    public function pushCreateAttributeValue(string $entityName, string $entityId, array|\stdClass $data, ?string $parentId = null): string
    {
        return $this->push($entityName, $entityId, 'createAttributeValue', $data, $parentId);
    }

    public function runForEntity(string $entityName, string $entityId): void
    {
        $key = "{$entityName}_{$entityId}";
        if (isset($this->executingRecords[$key])) {
            return;
        }

        $this->executingRecords[$key] = true;

        // the rows already executed by others may be still visible in the snapshot of the outer transaction
        $skippedIds = [];
        try {
            while (!empty($step = $this->fetchFirstStep(['entity_name' => $entityName, 'entity_id' => $entityId], $skippedIds))) {
                if (!$this->executeWithPredecessors($step, $skippedIds)) {
                    break;
                }
            }
        } finally {
            unset($this->executingRecords[$key]);
        }
    }

    protected function push(string $entityName, ?string $entityId, string $action, mixed $data, ?string $parentId): string
    {
        $payload = $this->preparePayload($data);
        $parentId = empty($parentId) ? null : $parentId;
        $hash = md5("{$entityName}_{$entityId}_{$action}_{$payload}_{$parentId}");

        $id = IdGenerator::uuid();
        $connection = $this->getConnection();

        $jobId = $this->executingStep['job_id'] ?? null;

        $actionExecutionId = $this->getActionExecutionContext()->getId();

        $connection->beginTransaction();
        try {
            $connection->createQueryBuilder()
                ->insert(self::TABLE)
                ->values([
                    'id'                                   => ':id',
                    'job_id'                               => ':jobId',
                    'action_execution_id'                  => ':actionExecutionId',
                    'parent_id'                            => ':parentId',
                    'entity_name'                          => ':entityName',
                    'entity_id'                            => ':entityId',
                    $connection->quoteIdentifier('action') => ':action',
                    'payload'                              => ':payload',
                    'hash'                                 => ':hash',
                    'attempts'                             => ':attempts',
                    'created_at'                           => ':createdAt',
                    'created_by_id'                        => ':createdById',
                ])
                ->setParameter('id', $id)
                ->setParameter('jobId', $jobId, Mapper::getParameterType($jobId))
                ->setParameter('actionExecutionId', $actionExecutionId, Mapper::getParameterType($actionExecutionId))
                ->setParameter('parentId', $parentId, Mapper::getParameterType($parentId))
                ->setParameter('entityName', $entityName)
                ->setParameter('entityId', $entityId, Mapper::getParameterType($entityId))
                ->setParameter('action', $action)
                ->setParameter('payload', $payload, Mapper::getParameterType($payload))
                ->setParameter('hash', $hash)
                ->setParameter('attempts', 0, ParameterType::INTEGER)
                ->setParameter('createdAt', date('Y-m-d H:i:s'))
                ->setParameter('createdById', $this->getEntityManager()->getUser()?->get('id'))
                ->executeStatement();
            $connection->commit();
        } catch (UniqueConstraintViolationException $e) {
            $connection->rollBack();

            return (string)$connection->createQueryBuilder()
                ->select('id')
                ->from(self::TABLE)
                ->where('hash = :hash')
                ->setParameter('hash', $hash)
                ->fetchOne();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $id;
    }

    protected function fetchFirstStep(array $criteria, array $skippedIds): ?array
    {
        $qb = $this->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(self::TABLE)
            ->orderBy('id', 'ASC')
            ->setFirstResult(0)
            ->setMaxResults(1);

        foreach ($criteria as $column => $value) {
            $qb->andWhere("$column = :$column")->setParameter($column, $value);
        }

        if (!empty($skippedIds)) {
            $qb->andWhere('id NOT IN (:skippedIds)')->setParameter('skippedIds', $skippedIds, Mapper::getParameterType($skippedIds));
        }

        return $qb->fetchAssociative() ?: null;
    }

    public function executeWithPredecessors(array $step, array &$skippedIds): bool
    {
        while (($predecessor = $this->fetchPredecessor($step, $skippedIds)) !== null) {
            $step = $predecessor;
        }

        if ($this->claimStep($step['id']) && !$this->executeStep($step['id'])) {
            return false;
        }

        $skippedIds[] = $step['id'];

        return true;
    }

    protected function fetchPredecessor(array $step, array $skippedIds): ?array
    {
        if (!empty($step['parent_id']) && !in_array($step['parent_id'], $skippedIds)) {
            $parent = $this->getConnection()->createQueryBuilder()
                ->select('*')
                ->from(self::TABLE)
                ->where('id = :id')
                ->setParameter('id', $step['parent_id'])
                ->fetchAssociative();

            if (!empty($parent)) {
                return $parent;
            }
        }

        if ($step['entity_id'] === null) {
            return null;
        }

        $qb = $this->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(self::TABLE)
            ->where('entity_name = :entityName')
            ->andWhere('entity_id = :entityId')
            ->andWhere('id < :id')
            ->orderBy('id', 'ASC')
            ->setFirstResult(0)
            ->setMaxResults(1)
            ->setParameter('entityName', $step['entity_name'])
            ->setParameter('entityId', $step['entity_id'])
            ->setParameter('id', $step['id']);

        if (!empty($skippedIds)) {
            $qb->andWhere('id NOT IN (:skippedIds)')->setParameter('skippedIds', $skippedIds, Mapper::getParameterType($skippedIds));
        }

        return $qb->fetchAssociative() ?: null;
    }

    protected function claimStep(string $id): bool
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $step = $this->lockStep($id);
            $claimed = $step !== null && $this->registerAttempt($step);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        if ($step !== null && !$claimed) {
            $this->finishExecutionIfDone($step['action_execution_id']);
        }

        return $claimed;
    }

    protected function registerAttempt(array $step): bool
    {
        if ((int)$step['attempts'] >= self::MAX_ATTEMPTS) {
            $this->failStep($step, sprintf($this->getLanguage()->translate('pendingEntityActionAttemptsExceeded', 'messages', 'ActionExecutionLog'), $step['attempts']));
            return false;
        }

        $this->getConnection()->createQueryBuilder()
            ->update(self::TABLE)
            ->set('attempts', 'attempts + 1')
            ->where('id = :id')
            ->setParameter('id', $step['id'])
            ->executeStatement();

        return true;
    }

    protected function lockStep(string $id): ?array
    {
        $sql = $this->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(self::TABLE)
            ->where('id = :id')
            ->getSQL();

        return $this->getConnection()->fetchAssociative("$sql FOR UPDATE", ['id' => $id]) ?: null;
    }

    protected function executeStep(string $id): bool
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $step = $this->lockStep($id);
            if ($step === null) {
                $connection->commit();
                return true;
            }

            $this->execute($step);
            $this->deleteSteps([$id]);

            $connection->commit();
        } catch (RetryableException $e) {
            $connection->rollBack();
            if ($connection->isTransactionActive()) {
                throw $e;
            }

            $this->getConnection()->createQueryBuilder()
                ->update(self::TABLE)
                ->set('attempts', 'attempts - 1')
                ->where('id = :id')
                ->andWhere('attempts > 0')
                ->setParameter('id', $id)
                ->executeStatement();
            return false;
        } catch (\Throwable $e) {
            $connection->rollBack();

            $GLOBALS['log']->error("Pending entity action $id failed: ({$e->getCode()}) {$e->getMessage()}");

            $connection->beginTransaction();
            try {
                $step = $this->lockStep($id);
                if ($step !== null) {
                    $this->failStep($step, $e->getMessage());
                }
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }
        }

        $this->finishExecutionIfDone($step['action_execution_id'] ?? null);

        return true;
    }

    protected function failStep(array $step, string $message): void
    {
        $childIds = [];
        $this->collectChildStepIds($step['id'], $childIds);

        $this->deleteSteps(array_merge([$step['id']], $childIds));

        if (!empty($childIds)) {
            $message .= "\n" . sprintf($this->getLanguage()->translate('pendingEntityActionsCanceled', 'messages', 'ActionExecutionLog'), count($childIds));
        }

        if (!empty($step['action_execution_id'])) {
            $this->getActionExecutionContext()->log('error', $step['entity_name'], $step['entity_id'], $message, $step['action_execution_id']);
        }
    }

    protected function execute(array $step): void
    {
        $previousUser = $this->container->get(UserContext::class)->getUser();
        $previousStep = $this->executingStep;

        $this->executingStep = $step;
        $this->getActionExecutionContext()->enter($step['action_execution_id']);
        try {
            $this->setUser($this->getSystemUser($step['created_by_id']));

            $this->executeAction($step);
        } catch (NotModified $e) {
        } finally {
            $this->getActionExecutionContext()->leave();
            $this->executingStep = $previousStep;
            if ($previousUser !== null) {
                $this->setUser($previousUser);
            }
        }
    }

    protected function executeAction(array $step): mixed
    {
        $payload = $step['payload'] === null ? null : json_decode($step['payload']);

        if ($payload === null && $step['action'] !== 'deleteEntity') {
            return self::NOT_EXECUTED;
        }

        if ($step['action'] === 'createAttributeValue') {
            return $this->createAttributeValue($step);
        }

        $service = $this->container->get('serviceFactory')->create($step['entity_name']);

        $previousPendingEntityActionId = null;
        if ($service instanceof AbstractRecordService) {
            $previousPendingEntityActionId = $service->getPendingEntityActionId();
            $service->setPendingEntityActionId($step['id']);
        }

        try {
            return match ($step['action']) {
                'createEntity' => $service->createEntity($payload),
                'updateEntity' => $service->updateEntity($step['entity_id'], $payload),
                'massUpdate'   => $service->massUpdate($payload->data, json_decode(json_encode($payload->params), true)),
                'deleteEntity' => $service->deleteEntity($step['entity_id']),
                'linkEntity'   => empty($payload->duplicateForeign)
                    ? $service->linkEntity($step['entity_id'], $payload->link, $payload->foreignId)
                    : $service->duplicateAndLinkEntity($step['entity_id'], $payload->link, $payload->foreignId),
                'unlinkEntity' => $service->unlinkEntity($step['entity_id'], $payload->link, $payload->foreignId),
                default        => throw new Error("Unknown pending entity action '{$step['action']}'."),
            };
        } finally {
            if ($service instanceof AbstractRecordService) {
                $service->setPendingEntityActionId($previousPendingEntityActionId);
            }
        }
    }

    protected function createAttributeValue(array $step): bool|string
    {
        $created = $this->container->get('serviceFactory')->create('Attribute')->createAttributeValue([
            'entityName' => $step['entity_name'],
            'entityId'   => $step['entity_id'],
            'data'       => json_decode($step['payload'], true),
        ]);

        if (!$created) {
            return self::NOT_EXECUTED;
        }

        $this->getActionExecutionContext()->log('update', $step['entity_name'], $step['entity_id']);

        return true;
    }

    protected function finishExecutionIfDone(?string $actionExecutionId): void
    {
        if (!empty($actionExecutionId)) {
            $this->getActionExecutionRepository()->finishIfDone($actionExecutionId);
        }
    }

    protected function deleteSteps(array $ids): void
    {
        $this->getConnection()->createQueryBuilder()
            ->delete(self::TABLE)
            ->where('id IN (:ids)')
            ->setParameter('ids', $ids, Mapper::getParameterType($ids))
            ->executeStatement();
    }

    protected function collectChildStepIds(string $parentId, array &$ids): void
    {
        $childIds = $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from(self::TABLE)
            ->where('parent_id = :parentId')
            ->setParameter('parentId', $parentId)
            ->fetchFirstColumn();

        foreach ($childIds as $childId) {
            $ids[] = $childId;
            $this->collectChildStepIds($childId, $ids);
        }
    }

    protected function getSystemUser(?string $userId): User
    {
        $userId = $userId ?? $this->container->get('config')->get('systemUserId');

        if (!isset($this->systemUsers[$userId])) {
            $userRepository = $this->getEntityManager()->getRepository('User');

            $user = $userRepository->get($userId);
            $systemUser = empty($user) ? $userRepository->getGlobalSystemUser() : $user->getSystemUser();
            $systemUser->set('isAdmin', true);

            $this->systemUsers[$userId] = $systemUser;
        }

        return $this->systemUsers[$userId];
    }

    protected function setUser(User $user): void
    {
        $this->getEntityManager()->setUser($user);
        $this->container->get(UserContext::class)->set($user);
    }

    protected function preparePayload(mixed $data): ?string
    {
        if ($data === null) {
            return null;
        }

        if (is_array($data) || is_object($data)) {
            return json_encode($data, JSON_UNESCAPED_UNICODE);
        }

        return (string)$data;
    }

    protected function getActionExecutionRepository(): ActionExecutionRepository
    {
        return $this->getEntityManager()->getRepository('ActionExecution');
    }

    protected function getActionExecutionContext(): ActionExecutionContext
    {
        return $this->container->get(ActionExecutionContext::class);
    }

    protected function getConnection(): Connection
    {
        return $this->container->get('dbal');
    }

    protected function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    protected function getLanguage(): Language
    {
        return $this->container->get('language');
    }
}
