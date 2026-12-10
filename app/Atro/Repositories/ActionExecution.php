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

namespace Atro\Repositories;

use Atro\Core\ActionExecutionContext;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\PendingEntityActionManager;
use Atro\Core\Templates\Repositories\Base;
use Atro\Core\Utils\Util;
use Atro\Entities\ActionExecution as ActionExecutionEntity;
use Atro\ORM\DB\RDB\Mapper;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\Entity;

class ActionExecution extends Base
{
    /**
     * @param ActionExecutionEntity $entity
     */
    protected function beforeSave(Entity $entity, array $options = [])
    {
        parent::beforeSave($entity, $options);

        if ($entity->isNew() && empty($entity->get('listScope')) && !empty($action = $entity->get('action'))) {
            $entity->set('listScope', $this->getListScope($action));
        }

        if ($entity->isNew() && empty($entity->get('jobId'))) {
            $entity->set('jobId', $this->getActionExecutionContext()->getJobId());
        }

        if ($entity->get('status') === 'running') {
            $entity->set('startedAt', (new \DateTime())->format('Y-m-d H:i:s'));
        }

        if (in_array($entity->get('status'), ['done', 'failed'])) {
            $entity->set('finishedAt', (new \DateTime())->format('Y-m-d H:i:s'));
        }
    }

    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        if ($entity->isNew()) {
            $this->getActionExecutionContext()->registerExecution($entity->get('id'));
        }

        if (
            in_array($entity->get('status'), ['done', 'failed'])
            && $entity->get('type') === 'manual'
            && !empty($entity->get('actionId'))
        ) {
            $delegatorUserId = $entity->get('createdBy')->get('delegatorId');

            if (!empty($delegatorUserId)) {
                $this->createNotification($entity, $delegatorUserId);

                $payload = @json_decode(json_encode($entity->get('payload')), true);
                if (!empty($payload['actionUserId']) && $payload['actionUserId'] !== $delegatorUserId) {
                    $this->createNotification($entity, $payload['actionUserId']);
                }
            }
        }
    }

    protected function beforeRemove(Entity $entity, array $options = [])
    {
        if ($entity->get('status') === 'running') {
            throw new BadRequest($this->translateException('runningExecutionCannotBeDeleted'));
        }

        parent::beforeRemove($entity, $options);
    }

    protected function createNotification(Entity $entity, string $userId): void
    {
        $notification = $this->getEntityManager()->getEntity('Notification');
        $notification->set('type', 'Message');
        $notification->set('message', sprintf($this->getLanguage()->translate('actionExecutionFinished', 'notifications', 'ActionExecution'), $entity->get('name'), $entity->id));

        $notification->set('relatedType', $entity->getEntityName());
        $notification->set('relatedId', $entity->get('id'));
        $notification->set('userId', $userId);

        $this->getEntityManager()->saveEntity($notification);
    }

    /**
     * The entity of the records created and updated by the action: the counters of the execution link to them.
     */
    public function getListScope(Entity $action): ?string
    {
        $types = ['create', 'update', 'createOrUpdate', 'createRendition'];
        foreach ($this->getMetadata()->get(['app', 'actionTypes'], []) as $type => $data) {
            if (!empty($data['filterable'])) {
                $types[] = $type;
            }
        }

        if (!in_array($action->get('type'), $types)) {
            return null;
        }

        return $action->getSubtype()?->get('targetEntity') ?? $action->get('sourceEntity');
    }

    public function prepareCount(ActionExecutionEntity $execution, string $field): void
    {
        if ($execution->get($field) !== null) {
            return;
        }

        $types = [
            'createdCount' => 'create',
            'updatedCount' => 'update',
            'deletedCount' => 'delete',
            'failedCount'  => 'error',
        ];

        $execution->set($field, $this->calculateCount($execution->get('id'), $types[$field]));

        if ($execution->get('status') !== 'running') {
            $this->getConnection()->createQueryBuilder()
                ->update('action_execution')
                ->set(Util::toUnderScore($field), ":$field")
                ->where('id=:id')
                ->setParameter('id', $execution->get('id'))
                ->setParameter($field, $execution->get($field))
                ->executeQuery();
        }
    }

    /**
     * The execution is done when everything it has started is done: its jobs and its pending entity actions.
     */
    public function finishIfDone(string $id): void
    {
        $activeJobId = $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from($this->getConnection()->quoteIdentifier('job'))
            ->where('action_execution_id = :id')
            ->andWhere('status IN (:statuses)')
            ->andWhere('deleted = :false')
            ->setFirstResult(0)
            ->setMaxResults(1)
            ->setParameter('id', $id)
            ->setParameter('statuses', ['Awaiting', 'Pending', 'Running'], Mapper::getParameterType(['Awaiting', 'Pending', 'Running']))
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchOne();

        if ($activeJobId !== false) {
            return;
        }

        $pendingStepId = $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from(PendingEntityActionManager::TABLE)
            ->where('action_execution_id = :id')
            ->setFirstResult(0)
            ->setMaxResults(1)
            ->setParameter('id', $id)
            ->fetchOne();

        if ($pendingStepId !== false) {
            return;
        }

        $execution = $this->get($id);
        if (!empty($execution) && $execution->get('status') === 'running') {
            $execution->set('status', 'done');
            $this->getEntityManager()->saveEntity($execution);
        }
    }

    /**
     * The executions created while the job was executed are finished with the error when the job has failed or has
     * been canceled, e.g. its process has died.
     */
    public function finishExecutionsOfJob(string $jobId, string $message): void
    {
        $ids = $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from('action_execution')
            ->where('job_id = :jobId')
            ->andWhere('status = :running')
            ->andWhere('deleted = :false')
            ->setParameter('jobId', $jobId)
            ->setParameter('running', 'running')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();

        foreach ($ids as $id) {
            $this->getActionExecutionContext()->log('error', null, null, $message, $id);
            $this->finishIfDone($id);
        }
    }

    /**
     * The executions created without a job are finished by their process, also on its fatal error. The execution of a
     * process that has been killed is finished here, an hour after the start.
     */
    public function finishForgottenRequestExecutions(): void
    {
        $ids = $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from('action_execution')
            ->where('status = :running')
            ->andWhere('job_id IS NULL')
            ->andWhere('started_at < :startedBefore')
            ->andWhere('deleted = :false')
            ->setParameter('running', 'running')
            ->setParameter('startedBefore', (new \DateTime('-1 hour'))->format('Y-m-d H:i:s'))
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();

        foreach ($ids as $id) {
            $this->finishIfDone($id);
        }
    }

    public function calculateCount(string $actionExecutionId, string $type): int
    {
        return $this->getEntityManager()->getRepository('ActionExecutionLog')
            ->select(['id'])
            ->where(['type' => $type, 'actionExecutionId' => $actionExecutionId])
            ->count();
    }

    public function isWorkflowLooping(string $workflowId, \stdClass $input): bool
    {
        $entityType  = $input->triggeredEntityType ?? null;
        $entityId    = $input->triggeredEntityId ?? null;

        if (empty($entityType) || empty($entityId)) {
            return false;
        }

        $threshold     = (int)$this->getConfig()->get('workflowLoopThreshold', 5);
        $windowMinutes = (int)$this->getConfig()->get('workflowLoopWindowMinutes', 5);
        $since         = (new \DateTime("-{$windowMinutes} minutes"))->format('Y-m-d H:i:s');

        $count = $this->getDbal()->createQueryBuilder()
            ->select('COUNT(*)')
            ->from('action_execution')
            ->where('workflow_id = :workflowId')
            ->andWhere('payload LIKE :entityType')
            ->andWhere('payload LIKE :entityId')
            ->andWhere('payload LIKE :importJobExists')
            ->andWhere('deleted = :false')
            ->andWhere('created_at > :since')
            ->setParameter('workflowId', $workflowId)
            ->setParameter('entityType', '%"triggeredEntityType":"' . $entityType . '"%')
            ->setParameter('entityId', '%"triggeredEntityId":"' . $entityId . '"%')
            ->setParameter('importJobExists', '%"importJobId":%')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('since', $since)
            ->fetchOne();

        return (int)$count >= $threshold;
    }

    protected function getActionExecutionContext(): ActionExecutionContext
    {
        return $this->container->get(ActionExecutionContext::class);
    }
}
