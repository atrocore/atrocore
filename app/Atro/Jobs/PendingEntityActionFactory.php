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

namespace Atro\Jobs;

use Atro\Core\PendingEntityActionManager;
use Atro\Entities\Job;
use Atro\ORM\DB\RDB\Mapper;
use Doctrine\DBAL\ParameterType;

/**
 * Gives the pending entity actions to the executors. The steps of one tree and the steps of one record are a group:
 * a group is given to one executor entirely, the biggest group to the least loaded executor. The factory finishes when
 * no steps are left to give, it does not wait for the executors. Nothing is done while another factory or an executor
 * is active.
 */
class PendingEntityActionFactory extends AbstractJob implements JobInterface
{
    public const int DEFAULT_MAX_EXECUTORS = 2;

    public function run(Job $job): void
    {
        $exist = $this
            ->getEntityManager()
            ->getRepository('Job')
            ->select(['id'])
            ->where([
                'id!='   => $job->get('id'),
                'type'   => PendingEntityActionManager::FACTORY_JOB_TYPE,
                'status' => 'Running'
            ])
            ->findOne();

        if (!empty($exist)) {
            return;
        }

        $exist = $this
            ->getEntityManager()
            ->getRepository('Job')
            ->select(['id'])
            ->where([
                'type'   => PendingEntityActionManager::EXECUTOR_JOB_TYPE,
                'status' => ['Pending', 'Running']
            ])
            ->findOne();

        if (!empty($exist)) {
            return;
        }

        $this->getManager()->finishExecutions();

        $maxExecutors = max(1, (int)$this->getConfig()->get('maxPendingEntityActionExecutors', self::DEFAULT_MAX_EXECUTORS));

        // the number of steps given to each executor
        $executors = [];
        $number = 0;

        while (!empty($steps = $this->fetchStepsWithoutExecutor())) {
            // the executor that has finished is not given the steps: they would wait for the next factory
            $executors = array_intersect_key($executors, array_flip($this->getActiveJobIds(array_keys($executors))));

            $groups = $this->groupSteps($steps);
            usort($groups, [$this, 'compareGroupsBySize']);

            // the new executor is visible to the job manager together with its steps
            $connection = $this->getEntityManager()->getDbal();
            $connection->beginTransaction();
            try {
                foreach ($groups as $ids) {
                    if (count($executors) < $maxExecutors) {
                        $executors[$this->createExecutor(++$number)] = 0;
                    }

                    $jobId = array_search(min($executors), $executors, true);
                    $executors[$jobId] += count($ids);

                    $this->assignSteps($ids, $jobId);
                }
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }
        }
    }

    /**
     * The steps not given to an executor yet and the steps of the executors that are not active anymore, e.g. failed
     * or canceled.
     */
    protected function fetchStepsWithoutExecutor(): array
    {
        $connection = $this->getEntityManager()->getDbal();

        return $connection->createQueryBuilder()
            ->select('s.id', 's.parent_id', 's.entity_name', 's.entity_id')
            ->from(PendingEntityActionManager::TABLE, 's')
            ->leftJoin('s', $connection->quoteIdentifier('job'), 'j', 'j.id = s.job_id AND j.status IN (:statuses) AND j.deleted = :false')
            ->where('j.id IS NULL')
            ->orderBy('s.id', 'ASC')
            ->setParameter('statuses', ['Pending', 'Running'], Mapper::getParameterType(['Pending', 'Running']))
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();
    }

    protected function assignSteps(array $ids, string $jobId): void
    {
        foreach (array_chunk($ids, 1000) as $chunk) {
            $this->getEntityManager()->getDbal()->createQueryBuilder()
                ->update(PendingEntityActionManager::TABLE)
                ->set('job_id', ':jobId')
                ->where('id IN (:ids)')
                ->setParameter('jobId', $jobId)
                ->setParameter('ids', $chunk, Mapper::getParameterType($chunk))
                ->executeStatement();
        }
    }

    /**
     * Returns the ids of the steps of each group: a step is in the group of its parent step and of the other steps of
     * its record.
     */
    protected function groupSteps(array $steps): array
    {
        $roots = [];
        foreach ($steps as $step) {
            $roots[$step['id']] = $step['id'];
        }

        $recordSteps = [];
        foreach ($steps as $step) {
            if (!empty($step['parent_id']) && isset($roots[$step['parent_id']])) {
                $this->joinGroups($roots, $step['id'], $step['parent_id']);
            }

            if ($step['entity_id'] !== null) {
                $key = "{$step['entity_name']}_{$step['entity_id']}";
                if (isset($recordSteps[$key])) {
                    $this->joinGroups($roots, $step['id'], $recordSteps[$key]);
                } else {
                    $recordSteps[$key] = $step['id'];
                }
            }
        }

        $groups = [];
        foreach ($steps as $step) {
            $groups[$this->findGroupRoot($roots, $step['id'])][] = $step['id'];
        }

        return array_values($groups);
    }

    protected function joinGroups(array &$roots, string $id1, string $id2): void
    {
        $root1 = $this->findGroupRoot($roots, $id1);
        $root2 = $this->findGroupRoot($roots, $id2);
        if ($root1 !== $root2) {
            $roots[$root2] = $root1;
        }
    }

    protected function findGroupRoot(array &$roots, string $id): string
    {
        while ($roots[$id] !== $id) {
            $roots[$id] = $roots[$roots[$id]];
            $id = $roots[$id];
        }

        return $id;
    }

    protected function compareGroupsBySize(array $group1, array $group2): int
    {
        return count($group2) <=> count($group1);
    }

    protected function createExecutor(int $number): string
    {
        $job = $this->getEntityManager()->getRepository('Job')->get();
        $job->set([
            'name'     => $this->translate('pendingEntityActions', 'labels', 'Job') . " ($number)",
            'type'     => PendingEntityActionManager::EXECUTOR_JOB_TYPE,
            'priority' => PendingEntityActionManager::JOB_PRIORITY,
        ]);
        $this->getEntityManager()->saveEntity($job);

        return $job->get('id');
    }

    protected function getActiveJobIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $jobs = $this
            ->getEntityManager()
            ->getRepository('Job')
            ->select(['id'])
            ->where([
                'id'     => $ids,
                'status' => ['Pending', 'Running']
            ])
            ->find();

        return array_column($jobs->toArray(), 'id');
    }

    protected function getManager(): PendingEntityActionManager
    {
        return $this->getContainer()->get(PendingEntityActionManager::class);
    }
}
