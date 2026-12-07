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

namespace Atro\ActionTypes;

use Atro\Core\ActionTypes\AbstractAction;
use Atro\Core\EventManager\Event;
use Atro\Core\Exceptions\NotModified;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotFound;
use Atro\DTOs\ActionResultDTO;
use Atro\Entities\ActionExecution;
use Espo\ORM\Entity;
use Atro\Core\Utils\Util;
use Atro\Core\Services\AbstractRecordService;

class Update extends AbstractAction
{
    public function execute(ActionExecution $execution, \stdClass $input): bool
    {
        return $this->executeWithResult($execution, $input)->toBool();
    }

    public function executeWithResult(ActionExecution $execution, \stdClass $input): ActionResultDTO
    {
        $action       = $execution->get('action');
        $sourceEntity = $this->getSourceEntity($action, $input);

        if (empty($action->getSubtype()?->get('applyToPreselectedRecords')) || (property_exists($input, 'where') && !empty($input->massAction))) {
            if (!property_exists($input, 'where')) {
                $templateData = [
                    'entity' => $sourceEntity
                ];
                $where = @json_decode($this->getTwig()->renderTemplate(json_encode($this->getWhere($action) ?? []), $templateData), true);
            } else {
                $where = $input->where;
            }

            $searchEntityType = $action->getSubtype()?->get('searchEntity') ?? $action->getSubtype()?->get('targetEntity');

            $this->validateEntityActionsEnabled($action, $searchEntityType, ['editDisabled']);

            /** @var \Atro\Core\SelectManagers\Base $selectManager */
            $selectManager = $this->container->get('selectManagerFactory')->create($searchEntityType);
            /** @var \Atro\Core\Templates\Repositories\Base $repository */
            $repository = $this->getEntityManager()->getRepository($searchEntityType);

            $selectParams = $selectManager->getSelectParams(['where' => $where], true, true);
            $repository->handleSelectParams($selectParams);
            $count = $repository->count($selectParams);

            if ($count === 0) {
                return ActionResultDTO::done(true, 'There are no records to update.');
            }

            if ($count > $this->getConfig()->get('massUpdateMaxCountWithoutJob', 200)) {
                // build chunks
                $chunks = [];

                $maxConcurrentJobs = $this->getConfig()->get('maxConcurrentJobs', 6);
                $maxChunkSize      = $this->getConfig()->get('massUpdateMaxChunkSize', 3000);
                $minChunkSize      = $this->getConfig()->get('massUpdateMinChunkSize', 400);

                $chunkSize = Util::getChunkSize($count, $maxChunkSize, $minChunkSize, $maxConcurrentJobs);

                $offset = 0;

                $select  = ['id'];
                $orderBy = 'id';
                if (!empty($this->getMetadata()->get(['entityDefs', $searchEntityType, 'fields', 'createdAt']))) {
                    $orderBy  = 'createdAt';
                    $select[] = $orderBy;
                }

                while (true) {
                    $collection = $repository
                        ->select($select)
                        ->limit($offset, $chunkSize)
                        ->order($orderBy)
                        ->find($selectParams);

                    $offset = $offset + $chunkSize;
                    $ids    = array_column($collection->toArray(), 'id');
                    if (empty($ids)) {
                        break;
                    }

                    $chunks[] = $ids;
                }

                $data = [
                    'actionExecutionId' => $execution->get('id'),
                    'sourceEntity'      => $action->get('sourceEntity'),
                    'sourceEntityId'    => $sourceEntity->id ?? null
                ];
                if (property_exists($input, 'queueData') && !empty($input->queueData['actionSetLinkerId'])) {
                    $data['actionSetLinkerId'] = $input->queueData['actionSetLinkerId'];
                } elseif (property_exists($input, 'actionSetLinkerId')) {
                    $data['actionSetLinkerId'] = $input->actionSetLinkerId;
                }

                foreach ($chunks as $index => $ids) {
                    $jobEntity = $this->getEntityManager()->getEntity('Job');
                    $jobEntity->set([
                        'name'    => $action->get('name') . " (" . ($index + 1) . "/" . count($chunks) . ")",
                        'type'    => 'MassUpdate',
                        'payload' => array_merge($data, ['ids' => $ids])
                    ]);
                    $this->getEntityManager()->saveEntity($jobEntity);
                }

                // the records are updated by jobs, the execution stays "running" until they are done
                return ActionResultDTO::queued();
            }

            $collection = $repository->find($selectParams);

            $result = false;
            foreach ($collection as $entity) {
                $repository->putToCache($entity->get('id'), $entity);
                if ($this->updateEntity($entity, $sourceEntity, $execution, $input)) {
                    $result = true;
                }
            }

            return ActionResultDTO::done($result);
        } else {
            if (empty($sourceEntity)) {
                throw new BadRequest('Action can be executed only from Source Entity.');
            }
        }

        $this->validateEntityActionsEnabled($action, $sourceEntity->getEntityName(), ['editDisabled']);

        return ActionResultDTO::done($this->updateEntity($sourceEntity, $sourceEntity, $execution, $input));
    }

    public function updateEntity(Entity $entity, ?Entity $triggeredEntity, ActionExecution $execution, \stdClass $input): bool
    {
        $action     = $execution->get('action');
        $actionData = $action->get('data');

        if (empty($action->getSubtype()?->get('updateType'))) {
            return false;
        }

        $log = $this->getEntityManager()->getRepository('ActionExecutionLog')->get();
        $log->set([
            'actionExecutionId' => $execution->id,
            'entityName'        => $entity->getEntityType(),
            'entityId'          => $entity->get('id')
        ]);

        $inputData = null;
        switch ($action->getSubtype()->get('updateType')) {
            case 'basic':
                $inputData = $actionData->fieldData ?? null;
                break;
            case 'script':
                if (!empty($action->getSubtype()->get('updateScript'))) {
                    $templateData = [
                        'entity' => $entity
                    ];
                    if (!empty($triggeredEntity)) {
                        $templateData['triggeredEntityType'] = $triggeredEntity->getEntityType();
                        $templateData['triggeredEntityId']   = $triggeredEntity->get('id');
                        $templateData['triggeredEntity']     = $triggeredEntity;
                    }
                    $outputJson = $this->container->get('twig')->renderTemplate($action->getSubtype()->get('updateScript'), $templateData);
                    $inputData  = @json_decode((string)$outputJson);
                    if (!is_object($inputData) && !is_array($inputData) && !empty(trim($outputJson))) {
                        $log->set('type', 'error');
                        $log->set('message', "Invalid Json for Update: " . $outputJson);
                        $this->getEntityManager()->saveEntity($log);

                        return false;
                    }
                }
                break;
        }

        if ($inputData === null) {
            $log->set('type', 'error');
            $log->set('message', "Payload is empty. Please check Script.");
            $this->getEntityManager()->saveEntity($log);

            return false;
        }

        if (empty($inputData)) {
            // Skip for empty payload
            return true;
        }

        $inputData->_workflowAction = !empty($input->triggeredEntityId);

        /** @var AbstractRecordService $service */
        $service = $this->getServiceFactory()->create($entity->getEntityType());

        // the services are shared: the mark of the pending step is restored after the update
        $previousPendingEntityActionId = null;
        if ($service instanceof AbstractRecordService) {
            $previousPendingEntityActionId = $service->getPendingEntityActionId();

            /** @var Event $event */
            $event = $input->event ?? null;
            if (!empty($event) && !empty($event->getArgument('options')['pendingEntityActionId'])) {
                $service->setPendingEntityActionId($event->getArgument('options')['pendingEntityActionId']);
            }
        }
        $cacheKey = $this->getEntityManager()->getRepository($entity->getEntityType())->getCacheKey($entity->get('id'));
        $this->getMemoryStorage()->delete($cacheKey);

        try {
            $service->updateEntity($entity->get('id'), $inputData);
            $log->set('type', 'update');
            $this->getEntityManager()->saveEntity($log);
        } catch (Forbidden|NotModified|NotFound $e) {
        } catch (\Throwable $e) {
            $log->set('type', 'error');
            $log->set('message', $e->getMessage());
            $this->getEntityManager()->saveEntity($log);
        } finally {
            if ($service instanceof AbstractRecordService) {
                $service->setPendingEntityActionId($previousPendingEntityActionId);
            }
        }

        return true;
    }

    public function useMassActions(Entity $action, \stdClass $input): bool
    {
        $where = $this->getWhere($action);
        if (empty($where)) {
            return false;
        }

        // if the where clause references the triggering entity (e.g. {{ entity.id }}), it's computed
        // differently for every selected source record, so each one must be processed individually
        // rather than resolving target records via a single combined query
        return (bool)preg_match('/\{\{\s*entity\b/', json_encode($where));
    }
}
