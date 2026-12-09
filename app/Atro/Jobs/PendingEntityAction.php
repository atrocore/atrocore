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

/**
 * Executes the groups of pending entity actions given to the job by the factory, together with the steps pushed by
 * their execution. A step left for a retry stops the job: its group is given to the next executor by the factory.
 */
class PendingEntityAction extends AbstractJob implements JobInterface
{
    public function run(Job $job): void
    {
        /** @var PendingEntityActionManager $manager */
        $manager = $this->getContainer()->get(PendingEntityActionManager::class);

        // the executed steps may be still visible to the next query of a repeatable read
        $skippedIds = [];
        while (!empty($step = $this->fetchFirstStep($job->get('id'), $skippedIds))) {
            if (!$manager->executeWithPredecessors($step, $skippedIds)) {
                break;
            }
        }
    }

    protected function fetchFirstStep(string $jobId, array $skippedIds): ?array
    {
        $qb = $this->getEntityManager()->getDbal()->createQueryBuilder()
            ->select('*')
            ->from(PendingEntityActionManager::TABLE)
            ->where('job_id = :jobId')
            ->orderBy('id', 'ASC')
            ->setFirstResult(0)
            ->setMaxResults(1)
            ->setParameter('jobId', $jobId);

        if (!empty($skippedIds)) {
            $qb->andWhere('id NOT IN (:skippedIds)')->setParameter('skippedIds', $skippedIds, Mapper::getParameterType($skippedIds));
        }

        return $qb->fetchAssociative() ?: null;
    }
}
