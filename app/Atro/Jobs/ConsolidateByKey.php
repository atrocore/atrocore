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

use Atro\Entities\Job;

class ConsolidateByKey extends AbstractJob implements JobInterface
{
    private const CLUSTER_JOB_TYPES = [
        'CreateClusters',
        'CreateClustersForMasterEntity',
        'ClusterMatchedRecords',
        'RejectInvalidClusterItems',
        'ConsolidateClustersAutomatically',
        'ConsolidateSingleClusterItems',
        'CreateClustersForOrphans',
        'DeleteInvalidMasterItems',
    ];

    private const POSTPONE_SECONDS = 60;

    public function run(Job $job): void
    {
        $consolidationId = $job->getPayload()['consolidationId'] ?? null;
        if (empty($consolidationId)) {
            return;
        }

        $consolidation = $this->getEntityManager()->getEntity('Consolidation', $consolidationId);
        if (empty($consolidation)) {
            return;
        }

        if (!empty($job->getPayload()['afterClusters']) && $this->getEntityManager()->getRepository('Job')->hasActiveJobs(self::CLUSTER_JOB_TYPES, $job->get('id'))) {
            $this->postpone($job);

            return;
        }

        $count = $this->getServiceFactory()->create('Consolidation')->consolidateAllByKey($consolidation);

        $job->set('message', sprintf($this->translate('recordsConsolidated', 'labels', 'Consolidation') . ': %s', $count));
    }

    protected function postpone(Job $job): void
    {
        $next = $this->getEntityManager()->getEntity('Job');
        $next->set([
            'name'        => $job->get('name'),
            'type'        => 'ConsolidateByKey',
            'status'      => 'Pending',
            'priority'    => $job->get('priority'),
            'ownerUserId' => $job->get('ownerUserId'),
            'executeTime' => (new \DateTime('+' . self::POSTPONE_SECONDS . ' seconds'))->format('Y-m-d H:i:s'),
            'payload'     => $job->getPayload(),
        ]);
        $this->getEntityManager()->saveEntity($next);

        $job->set('message', $this->translate('postponedUntilClustersAreCreated', 'labels', 'Consolidation'));
    }
}
