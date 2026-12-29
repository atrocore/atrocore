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

namespace Atro\Repositories;

use Atro\ActionTypes\Set;
use Atro\Core\ActionExecutionContext;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Error;
use Atro\Core\JobManager;
use Atro\Core\Templates\Repositories\Base;
use Atro\Entities\Job as JobEntity;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\Entity;

class Job extends Base
{
    public function hasActiveJobs(array $types, ?string $excludeId = null): bool
    {
        $where = [
            'type'   => $types,
            'status' => ['Pending', 'Running', 'Awaiting'],
        ];

        if (!empty($excludeId)) {
            $where['id!='] = $excludeId;
        }

        return $this->where($where)->count() > 0;
    }

    public function getLastSuccessfulStart(string $type): ?string
    {
        $startedAt = $this->getConnection()->createQueryBuilder()
            ->select('MAX(started_at)')
            ->from($this->getConnection()->quoteIdentifier('job'))
            ->where('type = :type')
            ->andWhere('status = :success')
            ->setParameter('type', $type)
            ->setParameter('success', 'Success')
            ->fetchOne();

        return $startedAt ?: null;
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        parent::beforeSave($entity, $options);

        if (empty($entity->get('executeTime'))) {
            $entity->set('executeTime', date('Y-m-d H:i:s'));
        }

        if (empty($entity->get('ownerUserId'))) {
            $entity->set('ownerUserId', $this->getEntityManager()->getUser()->get('id'));
        }

        if ($entity->isNew() && empty($entity->get('actionExecutionId'))) {
            $payload = $entity->getPayload();
            if (array_key_exists('actionExecutionId', $payload)) {
                $entity->set('actionExecutionId', $payload['actionExecutionId']);
            } elseif (($actionExecutionId = $this->container->get(ActionExecutionContext::class)->getId()) !== null) {
                $entity->set('actionExecutionId', $actionExecutionId);
                $payload['actionExecutionId'] = $actionExecutionId;
                $entity->set('payload', $payload);
            }
        }

        if (!$entity->isNew() && $entity->isAttributeChanged('status')) {
            if ($entity->get('status') === 'Pending') {
                $entity->set('pid', null);
                $entity->set('startedAt', null);
                $entity->set('endedAt', null);
                $entity->set('message', null);
            }

            if (!$entity->isNew() && !empty($entity->getFetched('status'))) {
                $transitions = [
                    "Running"  => [
                        "Pending"
                    ],
                    "Success"  => [
                        "Running"
                    ],
                    "Canceled" => [
                        "Pending",
                        "Running"
                    ],
                    "Awaiting" => [],
                    "Failed"   => [
                        "Pending",
                        "Running"
                    ],
                    "Pending"  => [
                        "Success",
                        "Canceled",
                        "Failed"
                    ]
                ];

                if (!isset($transitions[$entity->get('status')])) {
                    throw new Error("Unknown status '{$entity->get('status')}'.");
                }

                if (!in_array($entity->getFetched('status'), $transitions[$entity->get('status')])) {
                    throw new Error("It is impossible to change the status from '{$entity->getFetched('status')}' to '{$entity->get('status')}'.");
                }
            }
        }
    }

    /**
     * @param JobEntity $entity
     * @param array     $options
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        if ($entity->get('status') === 'Pending' && !empty($entity->get('type'))) {
            file_put_contents(JobManager::QUEUE_FILE, '1');
        }

        if ($entity->isAttributeChanged('status')) {
            $this->checkActionExecution($entity);

            if ($entity->get('status') === 'Canceled' && !empty($entity->get('pid'))) {
                exec("kill -9 {$entity->get('pid')}");
            }

            if (in_array($entity->get('status'), ['Success', 'Failed'])) {
                $className = $this->getMetadata()->get(['app', 'actionTypes', 'set', 'className']);
                if (empty($className)) {
                    return;
                }

                /** @var Set $actionTypeService */
                $actionTypeService = $this->container->get($className);
                $actionTypeService->checkJob($entity);
            }
        }
    }

    protected function beforeRemove(Entity $entity, array $options = [])
    {
        if ($entity->get('status') == 'Running') {
            throw new BadRequest($this->getLanguage()->translate('jobIsRunning', 'exceptions', 'Job'));
        }

        parent::beforeRemove($entity, $options);
    }

    public function checkActionExecution(JobEntity $job): void
    {
        if (in_array($job->get('status'), ['Failed', 'Canceled'], true)) {
            $message = $job->get('message') ?: "The Job '{$job->get('id')}' was " . strtolower($job->get('status')) . '.';
            $this->getEntityManager()->getRepository('ActionExecution')->finishExecutionsOfJob($job->get('id'), $message);
        }

        $actionExecutionId = $job->get('actionExecutionId');
        if (empty($actionExecutionId)) {
            return;
        }

        $this->getEntityManager()->getRepository('ActionExecution')->finishIfDone($actionExecutionId);
    }

    public function cancelPendingJobsOfScheduledJobs(array $scheduledJobIds): void
    {
        foreach ($scheduledJobIds as $scheduledJobId) {
            $this->getConnection()->createQueryBuilder()
                ->update($this->getConnection()->quoteIdentifier('job'))
                ->set('status', ':canceled')
                ->where('type = :type')
                ->andWhere('status = :pending')
                ->andWhere('payload LIKE :payload')
                ->andWhere('deleted = :false')
                ->setParameter('canceled', 'Canceled')
                ->setParameter('type', 'Action')
                ->setParameter('pending', 'Pending')
                ->setParameter('payload', '%"scheduledJobId":"' . $scheduledJobId . '"%')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->executeStatement();
        }
    }

    public function cancelMatchingJobs(string $matchingId): void
    {
        foreach (['FindMatchesForMatching', 'FindMatchesForRecords'] as $type) {
            while (true) {
                $jobs = $this->getEntityManager()->getRepository('Job')
                    ->where([
                        'type'   => $type,
                        'status' => ['Pending', 'Running']
                    ])
                    ->limit(0, 5000)
                    ->find();

                if (empty($jobs[0])) {
                    break;
                }

                foreach ($jobs as $job) {
                    $jobMatchingId = $job->getPayload()['matching']['id'] ?? null;
                    if ($jobMatchingId === $matchingId) {
                        $job->set('status', 'Canceled');
                        $this->getEntityManager()->saveEntity($job);
                    }
                }
            }
        }

        $this->getConnection()->createQueryBuilder()
            ->update($this->getConnection()->quoteIdentifier('job'))
            ->set('status', ':canceled')
            ->where('payload LIKE :payload')
            ->andWhere('status = :pending')
            ->andWhere('deleted = :false')
            ->andWhere('type = :type')
            ->setParameter('payload', '%"id":"' . $matchingId . '"%')
            ->setParameter('canceled', 'Canceled')
            ->setParameter('pending', 'Pending')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('type', 'FindMatchesForRecord')
            ->executeQuery();
    }
}
