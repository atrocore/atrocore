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

namespace Atro\Jobs\Cluster;

use Atro\Entities\Job;
use Atro\Jobs\AbstractJob;
use Atro\Jobs\JobInterface;

class CreateClusters extends AbstractJob implements JobInterface
{
    public function run(Job $job): void
    {
        $exists = $this->getEntityManager()->getRepository('Job')
            ->where([
                'id!='   => $job->id,
                'type'   => 'CreateClusters',
                'status' => 'Running'
            ])
            ->findOne();

        if (!empty($exists)) {
            return;
        }

        $masterEntities = [];
        foreach ($this->getEntityManager()->getRepository('Matching')->find() as $matching) {
            $masterEntities[$this->getMetadata()->get("scopes.{$matching->get('masterEntity')}.primaryEntityId") ?? $matching->get('masterEntity')] = true;
        }

        foreach (array_keys($masterEntities) as $masterEntity) {
            $jobEntity = $this->getEntityManager()->getEntity('Job');
            $jobEntity->set([
                'name'     => "Create Clusters for {$masterEntity}",
                'type'     => 'CreateClustersForMasterEntity',
                'status'   => 'Pending',
                'priority' => 30,
                'payload'  => [
                    'masterEntity' => $masterEntity
                ]
            ]);
            $this->getEntityManager()->saveEntity($jobEntity);
        }

        $this->createKeyConsolidationJobs();
    }

    protected function createKeyConsolidationJobs(): void
    {
        $consolidations = $this->getEntityManager()->getRepository('Consolidation')
            ->where([
                'grouping'                 => 'byKey',
                'consolidateAutomatically' => true,
            ])
            ->find();

        if (count($consolidations) === 0) {
            return;
        }

        $activeConsolidationIds = [];
        $activeJobs             = $this->getEntityManager()->getRepository('Job')
            ->where([
                'type'   => 'ConsolidateByKey',
                'status' => ['Pending', 'Running'],
            ])
            ->find();
        foreach ($activeJobs as $activeJob) {
            $activeConsolidationIds[] = $activeJob->getPayload()['consolidationId'] ?? null;
        }

        foreach ($consolidations as $consolidation) {
            if (in_array($consolidation->get('id'), $activeConsolidationIds, true)) {
                continue;
            }

            $jobEntity = $this->getEntityManager()->getEntity('Job');
            $jobEntity->set([
                'name'     => "Consolidate by key for {$consolidation->get('entityId')}",
                'type'     => 'ConsolidateByKey',
                'status'   => 'Pending',
                'priority' => 30,
                'payload'  => [
                    'consolidationId' => $consolidation->get('id'),
                    'afterClusters'   => true
                ]
            ]);
            $this->getEntityManager()->saveEntity($jobEntity);
        }
    }
}
