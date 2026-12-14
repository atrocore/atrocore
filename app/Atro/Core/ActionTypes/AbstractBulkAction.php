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

use Atro\Core\Exceptions\BadRequest;
use Atro\DTOs\ActionResultDTO;
use Atro\Entities\ActionExecution;
use Espo\ORM\Entity;
use Atro\Core\Utils\Util;

abstract class AbstractBulkAction extends AbstractAction
{
    abstract protected function processEntity(Entity $entity, Entity $log): bool;

    public function useMassActions(Entity $action, \stdClass $input): bool
    {
        return !empty($action->getSubtype()?->get('applyToPreselectedRecords'));
    }

    public function execute(ActionExecution $execution, \stdClass $input): bool
    {
        return $this->executeWithResult($execution, $input)->toBool();
    }

    public function executeWithResult(ActionExecution $execution, \stdClass $input): ActionResultDTO
    {
        $action       = $execution->get('action');
        $sourceEntity = $this->getSourceEntity($action, $input);

        if (empty($action->getSubtype()?->get('applyToPreselectedRecords'))) {
            $entityType = $action->getSubtype()?->get('searchEntity');
            $where      = $this->getWhere($action) ?? [];

            $selectManager = $this->container->get('selectManagerFactory')->create($entityType);
            $repository    = $this->getEntityManager()->getRepository($entityType);
            $selectParams  = $selectManager->getSelectParams(['where' => $where], true, true);
            $repository->handleSelectParams($selectParams);
            $count = $repository->count($selectParams);

            if ($count === 0) {
                return ActionResultDTO::done(true, 'There are no records to process.');
            }

            if ($count > $this->getConfig()->get('massUpdateMaxCountWithoutJob', 200)) {
                $this->dispatchChunkCreatorJob($action, $execution, $entityType, $where, $count);

                return ActionResultDTO::queued();
            }

            $collection = $repository->find($selectParams);

            foreach ($collection as $entity) {
                $this->runForEntity($entity, $execution);
            }

            return ActionResultDTO::done();
        }

        if (empty($sourceEntity)) {
            throw new BadRequest('Action can be executed only from Source Entity.');
        }

        return ActionResultDTO::done($this->runForEntity($sourceEntity, $execution));
    }

    public function runForEntity(Entity $entity, ActionExecution $execution): bool
    {
        $log = $this->getEntityManager()->getRepository('ActionExecutionLog')->get();
        $log->set([
            'actionExecutionId' => $execution->get('id'),
            'entityName'        => $entity->getEntityName(),
            'entityId'          => $entity->get('id'),
        ]);

        try {
            $result = $this->processEntity($entity, $log);
            if (!$result) {
                $log->set('type', 'error');
                if (empty($log->get('message'))) {
                    $log->set('message', 'Action was not applicable to this record.');
                }
            }
        } catch (\Throwable $e) {
            $result = false;
            $log->set('type', 'error');
            if (empty($log->get('message'))) {
                $log->set('message', $e->getMessage());
            }
        }

        if ($log->get('type') === 'error') {
            $this->getEntityManager()->saveEntity($log);
        }

        return $result;
    }

    protected function dispatchChunkCreatorJob(Entity $action, ActionExecution $execution, string $entityType, array $where, int $total): void
    {
        $maxConcurrentJobs = $this->getConfig()->get('maxConcurrentJobs', 6);
        $maxChunkSize      = $this->getConfig()->get('massUpdateMaxChunkSize', 3000);
        $minChunkSize      = $this->getConfig()->get('massUpdateMinChunkSize', 400);
        $chunkSize         = Util::getChunkSize($total, $maxChunkSize, $minChunkSize, $maxConcurrentJobs);

        $jobEntity = $this->getEntityManager()->getEntity('Job');
        $jobEntity->set([
            'name'    => 'Create chunk jobs: ' . $action->get('name'),
            'type'    => 'MassActionCreator',
            'payload' => [
                'entityName' => $entityType,
                'action'     => 'action',
                'total'      => $total,
                'chunkSize'  => $chunkSize,
                'params'     => [
                    'where'             => $where,
                    'additionalJobData' => [
                        'actionId'          => $action->get('id'),
                        'actionExecutionId' => $execution->get('id'),
                        'sourceEntity'      => $action->get('sourceEntity'),
                    ],
                ],
            ],
        ]);
        $this->getEntityManager()->saveEntity($jobEntity);
    }
}
