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

use Atro\Core\ActionManager;
use Atro\Entities\Job;

class Action extends AbstractJob implements JobInterface
{
    public function run(Job $job): void
    {
        $scheduledJobId = $job->getPayload()['scheduledJobId'] ?? null;
        if (empty($scheduledJobId)) {
            return;
        }

        $scheduledJob = $this->getEntityManager()->getEntity('ScheduledJob', $scheduledJobId);
        if (empty($scheduledJob) || empty($scheduledJob->get('actionId'))) {
            return;
        }

        $input = new \stdClass();
        $input->trigger = ActionManager::TRIGGER_SCHEDULED_JOB;
        $input->scheduledJobId = $scheduledJob->get('id');
        $input->job = $job;

        $this->getServiceFactory()->create('Action')->executeNow($scheduledJob->get('actionId'), $input);
    }
}
