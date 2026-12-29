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

namespace Atro\Core\ActionTypes;

use Atro\DTOs\ActionResultDTO;
use Atro\Entities\ActionExecution;
use Espo\ORM\Entity;

abstract class AbstractJobAction extends AbstractAction
{
    abstract protected function getJobType(): string;

    public function execute(ActionExecution $execution, \stdClass $input): bool
    {
        return $this->executeWithResult($execution, $input)->toBool();
    }

    public function executeWithResult(ActionExecution $execution, \stdClass $input): ActionResultDTO
    {
        $action = $execution->get('action');

        $exclusiveJobTypes = $this->getExclusiveJobTypes();
        if (!empty($exclusiveJobTypes) && $this->getEntityManager()->getRepository('Job')->hasActiveJobs($exclusiveJobTypes)) {
            $message = sprintf($this->container->get('language')->translate('previousRunIsNotFinished', 'exceptions', 'Action'), $action->get('name'));
            $execution->set('statusMessage', $message);
            $this->getEntityManager()->saveEntity($execution);

            return ActionResultDTO::skipped($message);
        }

        $payload = $this->getJobPayload($action);
        if (property_exists($input, 'actionSetLinkerId')) {
            $payload['actionSetLinkerId'] = $input->actionSetLinkerId;
        }

        $payload['actionExecutionId'] = $execution->get('id');

        $job = $this->getEntityManager()->getEntity('Job');
        $job->set([
            'name'    => $action->get('name'),
            'type'    => $this->getJobType(),
            'payload' => $payload,
        ]);
        $this->getEntityManager()->saveEntity($job);

        return ActionResultDTO::queued();
    }

    protected function getExclusiveJobTypes(): array
    {
        return [];
    }

    protected function getJobPayload(Entity $action): array
    {
        return [];
    }
}
