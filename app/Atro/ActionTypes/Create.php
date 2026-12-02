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
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotModified;
use Atro\Core\Exceptions\NotUnique;
use Atro\DTOs\ActionResultDTO;
use Atro\Entities\ActionExecution;
use Espo\ORM\Entity;
use Atro\Core\Services\AbstractRecordService;

class Create extends AbstractAction
{
    protected array $services = [];

    public function execute(ActionExecution $execution, \stdClass $input): bool
    {
        return $this->executeWithResult($execution, $input)->toBool();
    }

    public function executeWithResult(ActionExecution $execution, \stdClass $input): ActionResultDTO
    {
        $action = $execution->get('action');

        if (!empty($targetEntityName = $action->getSubtype()?->get('targetEntity'))) {
            $actions = $action->get('type') === 'createOrUpdate' ? ['createDisabled', 'editDisabled'] : ['createDisabled'];
            $this->validateEntityActionsEnabled($action, $targetEntityName, $actions);
        }

        if (!empty($searchEntityName = $action->getSubtype()?->get('searchEntity'))) {
            /** @var \Atro\Core\SelectManagers\Base $selectManager */
            $selectManager = $this->container->get('selectManagerFactory')->create($searchEntityName);

            /** @var \Atro\Core\Templates\Repositories\Base $repository */
            $repository = $this->getEntityManager()->getRepository($searchEntityName);

            $where = json_decode(json_encode($this->getWhere($action) ?? []), true);

            $selectParams = $selectManager->getSelectParams(['where' => $where], true, true);
            $repository->handleSelectParams($selectParams);
            $count = $repository->count($selectParams);

            if ($count === 0) {
                return ActionResultDTO::done(true, 'There are no records to create from.');
            }

            $offset = 0;
            $limit = $this->getConfig()->get('massCreateMaxChunkSize', 3000);

            if ($count >= $limit) {
                while (true) {
                    $collection = $repository
                        ->select(['id'])
                        ->limit($offset, $limit)
                        ->order('id', 'ASC')
                        ->find($selectParams);

                    if (empty($collection[0])) {
                        break;
                    }

                    $offset = $offset + $limit;

                    $jobEntity = $this->getEntityManager()->getEntity('Job');
                    $jobEntity->set([
                        'name'    => "Mass create of '{$action->getSubtype()?->get('targetEntity')}'",
                        'type'    => 'MassCreate',
                        'status'  => 'Pending',
                        'payload' => [
                            'ids'               => array_column($collection->toArray(), 'id'),
                            'actionExecutionId' => $execution->get('id'),
                            'input'             => $input,
                        ]
                    ]);
                    $this->getEntityManager()->saveEntity($jobEntity);
                }

                // the records are created by jobs, the execution stays "running" until they are done
                return ActionResultDTO::queued();
            } else {
                foreach ($repository->find($selectParams) as $entity) {
                    $this->createEntity($entity, $execution, $input);
                }
            }
        } else {
            $entity = null;
            if (property_exists($input, 'triggeredEntity')) {
                $entity = $input->triggeredEntity;
            } elseif (property_exists($input, 'triggeredEntityType') && property_exists($input, 'triggeredEntityId')) {
                $entity = $this->getEntityManager()->getRepository($input->triggeredEntityType)->get($input->triggeredEntityId);
                if (empty($entity)) {
                    return ActionResultDTO::skipped('The triggered record does not exist.');
                }
            } elseif (!empty($action->get('sourceEntity')) && property_exists($input, 'entityId')) {
                $entity = $this->getEntityManager()->getRepository($action->get('sourceEntity'))->get($input->entityId);
                if (empty($entity)) {
                    return ActionResultDTO::skipped('The source record does not exist.');
                }
            }

            $this->createEntity($entity, $execution, $input);
        }

        return ActionResultDTO::done();
    }

    public function createEntity(?Entity $entity, ActionExecution $execution, \stdClass $input): bool
    {
        $action = $execution->get('action');
        $targetEntityName = $action->getSubtype()?->get('targetEntity');
        $actionData = $action->get('data');

        if (empty($action->getSubtype()?->get('updateType'))) {
            return false;
        }

        $log = $this->getEntityManager()->getRepository('ActionExecutionLog')->get();
        $log->set([
            'actionExecutionId' => $execution->id,
            'entityName'        => $targetEntityName
        ]);

        $inputData = null;
        switch ($action->getSubtype()->get('updateType')) {
            case 'basic':
                $inputData = $actionData->fieldData ?? null;
                break;
            case 'script':
                if (!empty($action->getSubtype()->get('updateScript'))) {
                    $templateData = [
                        'entity'              => $entity,
                        'triggeredEntityType' => $input->triggeredEntityType ?? null,
                        'triggeredEntityId'   => $input->triggeredEntityId ?? null,
                    ];
                    $outputJson = $this->container->get('twig')
                        ->renderTemplate($action->getSubtype()->get('updateScript'), $templateData);
                    $input = @json_decode((string)$outputJson);
                    if ($input === null) {
                        $log->set('type', 'error');
                        $log->set('message', "Action '{$action->get('name')}' failed. Script generated invalid JSON: $outputJson");
                        $this->getEntityManager()->saveEntity($log);

                        return false;
                    }
                    $inputData = $input;
                }
                break;
        }

        if ($inputData === null) {
            $log->set('type', 'error');
            $log->set('message', "Payload is empty. Please check Script.");
            $this->getEntityManager()->saveEntity($log);

            return false;
        }

        $inputData->_workflowAction = true;

        $log->set('payload', $inputData);

        if (property_exists($inputData, 'id')) {
            $existed = $this->getEntityManager()->getEntity($targetEntityName, $inputData->id);
            if (!empty($existed)) {
                if ($action->get('type') === 'createOrUpdate') {
                    try {
                        $this->getService($targetEntityName)->updateEntity($existed->id, $inputData);

                        $log->set('type', 'update');
                        $log->set('entityId', $existed->id);
                        $this->getEntityManager()->saveEntity($log);
                    } catch (Forbidden|NotModified $e) {
                    } catch (\Throwable $e) {
                        $log->set('type', 'error');
                        $log->set('message', $e->getMessage());
                        $this->getEntityManager()->saveEntity($log);
                    }
                }
                return true;
            }
        }

        try {
            $id = $this->getService($targetEntityName)->createEntity($inputData);

            $log->set('type', 'create');
            $log->set('entityId', $id);
            $this->getEntityManager()->saveEntity($log);
        } catch (Forbidden|NotUnique $e) {
        } catch (\Throwable $e) {
            $log->set('type', 'error');
            $log->set('message', $e->getMessage());
            $this->getEntityManager()->saveEntity($log);
        }

        return true;
    }

    protected function getService(string $name): AbstractRecordService
    {
        if (!isset($this->services[$name])) {
            $this->services[$name] = $this->getServiceFactory()->create($name);
        }

        return $this->services[$name];
    }
}