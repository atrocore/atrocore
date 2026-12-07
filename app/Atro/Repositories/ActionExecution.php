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

use Atro\Core\Templates\Repositories\Base;
use Atro\Core\Utils\Util;
use Atro\Entities\ActionExecution as ActionExecutionEntity;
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

        if (in_array($entity->get('status'), ['done', 'failed']) && $entity->get('type') === 'manual') {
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

    public function finish(string $id): void
    {
        $now = (new \DateTime())->format('Y-m-d H:i:s');

        $this->getConnection()->createQueryBuilder()
            ->update('action_execution')
            ->set('status', ':done')
            ->set('finished_at', ':now')
            ->set('modified_at', ':now')
            ->where('id = :id')
            ->andWhere('status = :running')
            ->setParameter('done', 'done')
            ->setParameter('running', 'running')
            ->setParameter('now', $now)
            ->setParameter('id', $id)
            ->executeStatement();
    }

    /**
     * The finished execution gets new log entries: its counters are calculated again.
     */
    public function reopen(string $id): void
    {
        $this->getConnection()->createQueryBuilder()
            ->update('action_execution')
            ->set('status', ':running')
            ->set('finished_at', 'NULL')
            ->set('created_count', 'NULL')
            ->set('updated_count', 'NULL')
            ->set('failed_count', 'NULL')
            ->where('id = :id')
            ->andWhere('status <> :running')
            ->setParameter('running', 'running')
            ->setParameter('id', $id)
            ->executeStatement();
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
}
