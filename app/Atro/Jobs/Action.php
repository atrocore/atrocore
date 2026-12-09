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
use Atro\Core\Exceptions\Error;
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
        if (empty($scheduledJob)) {
            throw new Error("Scheduled job '$scheduledJobId' not found.");
        }

        $action = $scheduledJob->get('action');
        if (empty($action)) {
            throw new Error("The action of the scheduled job '{$scheduledJob->get('name')}' not found.");
        }

        if (empty($action->get('isActive'))) {
            throw new Error("The action '{$action->get('name')}' of the scheduled job '{$scheduledJob->get('name')}' is not active.");
        }

        $input = new \stdClass();
        $input->trigger = ActionManager::TRIGGER_SCHEDULED_JOB;
        $input->scheduledJobId = $scheduledJob->get('id');
        $input->job = $job;

        $this->getServiceFactory()->create('Action')->executeNow($action->get('id'), $input);
    }
}
