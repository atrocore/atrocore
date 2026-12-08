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

        $payload = $this->getJobPayload($action);
        if (property_exists($input, 'actionSetLinkerId')) {
            $payload['actionSetLinkerId'] = $input->actionSetLinkerId;
        }

        // the execution is done when the job is done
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

    protected function getJobPayload(Entity $action): array
    {
        return [];
    }
}
