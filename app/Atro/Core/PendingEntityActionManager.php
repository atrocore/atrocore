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

use Atro\Core\Exceptions\NotModified;
use Atro\Core\Services\AbstractRecordService;
use Atro\Core\Utils\IdGenerator;
use Atro\Core\Utils\Language;
use Atro\Entities\User;
use Atro\ORM\DB\RDB\Mapper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\EntityManager;

/**
 * The deferred actions with the related records: create, update, delete, link, unlink or another
 * method of the service of the entity. Each action is a step kept in the table "pending_entity_action". The steps
 * pushed by one process belong to one Job, which executes them in the background, and to its Action Execution, which
 * logs them. A step is executed by whoever comes first: the Job or an access to the record of the step.
 *
 * A step is executed by the system user on behalf of the user who made the original change: the access rights are
 * checked only for the record changed by the user.
 */
class PendingEntityActionManager
{
    public const string TABLE = 'pending_entity_action';

    public const string JOB_TYPE = 'PendingEntityAction';

    public const int JOB_PRIORITY = 200;

    protected const string NOT_EXECUTED = 'notExecuted';

    protected ?string $jobId = null;

    /**
     * The Job of the step being executed: the steps pushed by its execution belong to the same Job.
     */
    protected ?string $executingJobId = null;

    protected array $executingRecords = [];

    protected array $actionExecutionIds = [];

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

    public function pushMassUpdate(string $entityName, mixed $data, array $params, ?string $parentId = null): string
    {
        return $this->push($entityName, null, 'massUpdate', ['data' => $data, 'params' => $params], $parentId);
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

    /**
     * A step calling the method of the service of the entity with the data as the only argument.
     */
    public function pushServiceMethod(string $entityName, string $method, mixed $data, ?string $parentId = null): string
    {
        return $this->push($entityName, null, $method, $data, $parentId);
    }

    /**
     * The pending steps of the record are executed before the record is read or changed.
     */
    public function runForEntity(string $entityName, string $entityId): void
    {
        $key = "{$entityName}_{$entityId}";
        if (isset($this->executingRecords[$key])) {
            return;
        }

        $this->executingRecords[$key] = true;
        try {
            while (!empty($step = $this->fetchNextStep(null, $entityName, $entityId))) {
                $this->execute($step);
            }
        } finally {
            unset($this->executingRecords[$key]);
        }
    }

    public function runForJob(string $jobId): void
    {
        while (!empty($step = $this->fetchNextStep($jobId))) {
            $this->execute($step);
        }
    }

    /**
     * The steps left without a Job, e.g. pushed after their Job has finished, get a new Job.
     */
    public function assignJobToOrphanedSteps(): void
    {
        $rows = $this->getConnection()->createQueryBuilder()
            ->select('pu.entity_name')
            ->from(self::TABLE, 'pu')
            ->leftJoin('pu', $this->getConnection()->quoteIdentifier('job'), 'j', 'j.id = pu.job_id AND j.status IN (:statuses) AND j.deleted = :false')
            ->where('j.id IS NULL')
            ->orderBy('pu.id', 'ASC')
            ->setFirstResult(0)
            ->setMaxResults(1)
            ->setParameter('statuses', ['Pending', 'Running'], Mapper::getParameterType(['Pending', 'Running']))
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();

        if (empty($rows)) {
            return;
        }

        $jobId = $this->createJob($rows[0]['entity_name']);

        $orphanedJobIds = $this->getConnection()->createQueryBuilder()
            ->select('DISTINCT pu.job_id')
            ->from(self::TABLE, 'pu')
            ->leftJoin('pu', $this->getConnection()->quoteIdentifier('job'), 'j', 'j.id = pu.job_id AND j.status IN (:statuses) AND j.deleted = :false')
            ->where('j.id IS NULL')
            ->andWhere('pu.job_id IS NOT NULL')
            ->setParameter('statuses', ['Pending', 'Running'], Mapper::getParameterType(['Pending', 'Running']))
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();

        $qb = $this->getConnection()->createQueryBuilder()
            ->update(self::TABLE)
            ->set('job_id', ':jobId')
            ->where('job_id IS NULL')
            ->setParameter('jobId', $jobId);

        if (!empty($orphanedJobIds)) {
            $qb
                ->orWhere('job_id IN (:orphanedJobIds)')
                ->setParameter('orphanedJobIds', $orphanedJobIds, Mapper::getParameterType($orphanedJobIds));
        }

        $qb->executeStatement();
    }

    protected function push(string $entityName, ?string $entityId, string $action, mixed $data, ?string $parentId): string
    {
        $payload = $this->preparePayload($data);
        $parentId = empty($parentId) ? null : $parentId;
        $hash = md5("{$entityName}_{$entityId}_{$action}_{$payload}_{$parentId}");

        $id = IdGenerator::uuid();
        $connection = $this->getConnection();

        // the step is pushed within the transaction of the change: a duplicate must not abort it
        $connection->beginTransaction();
        try {
            $connection->createQueryBuilder()
                ->insert(self::TABLE)
                ->values([
                    'id'                                   => ':id',
                    'job_id'                               => ':jobId',
                    'parent_id'                            => ':parentId',
                    'entity_name'                          => ':entityName',
                    'entity_id'                            => ':entityId',
                    $connection->quoteIdentifier('action') => ':action',
                    'payload'                              => ':payload',
                    'hash'                                 => ':hash',
                    'created_at'                           => ':createdAt',
                    'created_by_id'                        => ':createdById',
                ])
                ->setParameter('id', $id)
                ->setParameter('jobId', $this->getJobId($entityName))
                ->setParameter('parentId', $parentId, Mapper::getParameterType($parentId))
                ->setParameter('entityName', $entityName)
                ->setParameter('entityId', $entityId, Mapper::getParameterType($entityId))
                ->setParameter('action', $action)
                ->setParameter('payload', $payload, Mapper::getParameterType($payload))
                ->setParameter('hash', $hash)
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

    protected function getJobId(string $entityName): string
    {
        if ($this->executingJobId !== null) {
            return $this->executingJobId;
        }

        if ($this->jobId === null || !$this->isJobActive($this->jobId)) {
            $this->jobId = $this->createJob($entityName);
        }

        return $this->jobId;
    }

    protected function isJobActive(string $jobId): bool
    {
        $status = $this->getConnection()->createQueryBuilder()
            ->select('status')
            ->from($this->getConnection()->quoteIdentifier('job'))
            ->where('id = :id')
            ->andWhere('deleted = :false')
            ->setParameter('id', $jobId)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchOne();

        return in_array($status, ['Pending', 'Running'], true);
    }

    protected function createJob(string $entityName): string
    {
        $name = $this->getLanguage()->translate('pendingEntityActions', 'labels', 'Job');

        $execution = $this->getEntityManager()->getRepository('ActionExecution')->get();
        $execution->set([
            'name'      => $name,
            'type'      => 'system',
            'status'    => 'running',
            'listScope' => $entityName,
        ]);
        $this->getEntityManager()->saveEntity($execution);

        $job = $this->getEntityManager()->getRepository('Job')->get();
        $job->set([
            'name'     => $name,
            'type'     => self::JOB_TYPE,
            'priority' => self::JOB_PRIORITY,
            'payload'  => ['actionExecutionId' => $execution->get('id')],
        ]);
        $this->getEntityManager()->saveEntity($job);

        return $job->get('id');
    }

    /**
     * The next step of the Job or of the record. A step whose parent step is not executed yet is preceded by it.
     */
    protected function fetchNextStep(?string $jobId, ?string $entityName = null, ?string $entityId = null): ?array
    {
        $qb = $this->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(self::TABLE)
            ->orderBy('id', 'ASC')
            ->setFirstResult(0)
            ->setMaxResults(1);

        if ($jobId !== null) {
            $qb->andWhere('job_id = :jobId')->setParameter('jobId', $jobId);
        }

        if ($entityName !== null && $entityId !== null) {
            $qb
                ->andWhere('entity_name = :entityName')
                ->andWhere('entity_id = :entityId')
                ->setParameter('entityName', $entityName)
                ->setParameter('entityId', $entityId);
        }

        $step = $qb->fetchAssociative() ?: null;

        while (!empty($step['parent_id']) && !empty($parent = $this->fetchStep($step['parent_id']))) {
            $step = $parent;
        }

        return $step;
    }

    protected function fetchStep(string $id): ?array
    {
        return $this->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(self::TABLE)
            ->where('id = :id')
            ->setParameter('id', $id)
            ->fetchAssociative() ?: null;
    }

    /**
     * The step is executed by the process that has removed its row: it prevents the execution of the same step by the
     * Job and by an access to the record at the same time.
     */
    protected function claimStep(string $id): bool
    {
        return $this->getConnection()->createQueryBuilder()
                ->delete(self::TABLE)
                ->where('id = :id')
                ->setParameter('id', $id)
                ->executeStatement() === 1;
    }

    protected function execute(array $step): void
    {
        if (!$this->claimStep($step['id'])) {
            return;
        }

        $previousUser = $this->container->get(UserContext::class)->getUser();

        $log = $this->getEntityManager()->getRepository('ActionExecutionLog')->get();
        $log->set([
            'actionExecutionId' => $this->getActionExecutionId($step['job_id']),
            'entityName'        => $step['entity_name'],
            'entityId'          => $step['entity_id'],
        ]);

        $previousJobId = $this->executingJobId;
        $this->executingJobId = $step['job_id'];
        try {
            $this->setUser($this->getSystemUser($step['created_by_id']));

            $result = $this->executeAction($step);
            if ($result === self::NOT_EXECUTED) {
                return;
            }

            $log->set('type', $step['action'] === 'createEntity' ? 'create' : 'update');
            if ($step['action'] === 'createEntity' && is_string($result)) {
                $log->set('entityId', $result);
            }
        } catch (NotModified $e) {
            return;
        } catch (\Throwable $e) {
            $GLOBALS['log']->error("Pending entity action {$step['id']} failed: ({$e->getCode()}) {$e->getMessage()}");

            $message = $e->getMessage();
            if (!empty($canceled = $this->cancelChildSteps($step['id']))) {
                $message .= "\n" . sprintf($this->getLanguage()->translate('pendingEntityActionsCanceled', 'messages', 'ActionExecutionLog'), $canceled);
            }

            $log->set('type', 'error');
            $log->set('message', $message);
        } finally {
            $this->executingJobId = $previousJobId;
            if ($previousUser !== null) {
                $this->setUser($previousUser);
            }
        }

        if (!empty($log->get('actionExecutionId'))) {
            $this->getEntityManager()->saveEntity($log);
        }
    }

    /**
     * A step without data changes nothing: it only makes an access to its record wait for its parent step.
     */
    protected function executeAction(array $step): mixed
    {
        $payload = $step['payload'] === null ? null : json_decode($step['payload']);

        if ($payload === null && in_array($step['action'], ['createEntity', 'updateEntity', 'massUpdate', 'linkEntity', 'unlinkEntity'])) {
            return self::NOT_EXECUTED;
        }

        $service = $this->container->get('serviceFactory')->create($step['entity_name']);

        // the services are shared: the mark of the step is restored for the step executed before it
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
                default        => $payload === null
                    ? $service->{$step['action']}()
                    : $service->{$step['action']}(json_decode($step['payload'], true)),
            };
        } finally {
            if ($service instanceof AbstractRecordService) {
                $service->setPendingEntityActionId($previousPendingEntityActionId);
            }
        }
    }

    /**
     * Removes the descendant steps of the failed step: they are based on its result.
     */
    protected function cancelChildSteps(string $id): int
    {
        $ids = [];
        $this->collectChildStepIds($id, $ids);

        if (empty($ids)) {
            return 0;
        }

        $this->getConnection()->createQueryBuilder()
            ->delete(self::TABLE)
            ->where('id IN (:ids)')
            ->setParameter('ids', $ids, Mapper::getParameterType($ids))
            ->executeStatement();

        return count($ids);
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

    protected function getActionExecutionId(?string $jobId): ?string
    {
        if ($jobId === null) {
            return null;
        }

        if (!array_key_exists($jobId, $this->actionExecutionIds)) {
            $payload = $this->getConnection()->createQueryBuilder()
                ->select('payload')
                ->from($this->getConnection()->quoteIdentifier('job'))
                ->where('id = :id')
                ->setParameter('id', $jobId)
                ->fetchOne();

            $this->actionExecutionIds[$jobId] = @json_decode((string)$payload, true)['actionExecutionId'] ?? null;
        }

        return $this->actionExecutionIds[$jobId];
    }

    /**
     * The system user acting on behalf of the user is an administrator: the access rights are not checked for the
     * records changed by the steps.
     */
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
