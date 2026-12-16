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

namespace Atro\ActionTypes;

use Atro\Core\ActionTypes\AbstractAction;
use Atro\DTOs\ActionResultDTO;
use Atro\Entities\ActionExecution;
use Espo\ORM\Entity;

class Set extends AbstractAction
{
    public function execute(ActionExecution $execution, \stdClass $input): bool
    {
        return $this->executeWithResult($execution, $input)->toBool();
    }

    /**
     * @deprecated Use executeWithResult(). Kept for backward compatibility.
     */
    public function executeNow(Entity $action, \stdClass $input): bool
    {
        return $this->execute($this->createFakeExecution($action), $input);
    }

    public function executeWithResult(ActionExecution $execution, \stdClass $input): ActionResultDTO
    {
        $action = $execution->get('action');

        $linker = $this->getEntityManager()->getRepository('ActionSetLinker')
            ->where([
                'setId'    => $action->get('id'),
                'isActive' => true
            ])
            ->order('sortOrder', 'ASC')
            ->findOne();

        if (empty($linker)) {
            return ActionResultDTO::skipped('The action set has no active actions.');
        }

        $result = $this->runAction($linker, $input);

        if ($result->inBackground !== false) {
            $this->markExecutionDone($execution);
        }

        return $result;
    }

    public function executeAction(Entity $current, \stdClass $input): bool
    {
        return $this->runAction($current, $input)->toBool();
    }

    public function runAction(Entity $current, \stdClass $input): ActionResultDTO
    {
        if ($current->getEntityName() != 'ActionSetLinker') {
            return ActionResultDTO::skipped();
        }

        if (empty($action = $current->get('action'))) {
            return ActionResultDTO::skipped();
        }

        if (!empty($input->triggeredEntityType) && !empty($action->get('sourceEntity'))) {
            $action->set('sourceEntity', $input->triggeredEntityType);
        }

        if (property_exists($input, 'actionSetLinkerId')) {
            unset($input->actionSetLinkerId);
        }

        if (empty($input->actionSetInitialInput)) {
            $input->actionSetInitialInput = $this->prepareInitialInput($input);
        }

        $input->actionSetLinkerId = $current->get('id');

        $result = $this->getActionManager()->execute($action, $input);

        if (!$this->waitsForJobs($result) && !empty($next = $this->getNextAction($current))) {
            $nextResult = $this->runAction($next, $input);

            if (!$nextResult->executed) {
                return $result;
            }

            $success = (!$result->executed || $result->success) && $nextResult->success;

            return new ActionResultDTO(true, $nextResult->inBackground, $success, $nextResult->message ?? $result->message);
        }

        return $result;
    }

    protected function waitsForJobs(ActionResultDTO $result): bool
    {
        return $result->executed && $result->inBackground === true;
    }

    public function getNextAction(Entity $entity): ?Entity
    {
        if ($entity->getEntityType() != 'ActionSetLinker') {
            return null;
        }

        return $this
            ->getEntityManager()
            ->getRepository('ActionSetLinker')
            ->where([
                'setId'      => $entity->get('setId'),
                'sortOrder>' => $entity->get('sortOrder'),
                'isActive'   => true
            ])
            ->order('sortOrder', 'ASC')
            ->findOne();
    }

    public function checkJob(Entity $entity): void
    {
        if ($entity->getEntityType() !== 'Job') {
            return;
        }

        $payload = json_decode(json_encode($entity->get('payload') ?? []), true);
        $linkerId = $this->searchValueByKey($payload, 'actionSetLinkerId');
        if (!is_string($linkerId) || $linkerId === '') {
            return;
        }

        $current = $this->getEntityManager()->getEntity('ActionSetLinker', $linkerId);
        if (empty($current)) {
            return;
        }

        $exist = $this
            ->getEntityManager()
            ->getRepository('Job')
            ->where([
                'status'   => ['Pending', 'Running'],
                'payload*' => '%"actionSetLinkerId":"' . $current->get('id') . '"%'
            ])
            ->find();

        if (count($exist) == 0 && !empty($next = $this->getNextAction($current))) {
            $data = $entity->get('payload');
            $data = empty($data) ? [] : json_decode(json_encode($data), true);

            $initialInput = $this->searchValueByKey($data, 'actionSetInitialInput');
            if (!empty($initialInput)) {
                $this->executeAction($next, (object)$initialInput);
            } else {
                $input = new \stdClass();
                if (!empty($data['where'])) {
                    $input->where = $data['where'];
                }

                $this->executeAction($next, $input);
            }
        }
    }

    protected function prepareInitialInput(\stdClass $input): array
    {
        $result = [];
        foreach (['entityId', 'where', 'triggeredEntityType', 'triggeredEntityId'] as $key) {
            if (property_exists($input, $key) && $input->$key !== null && $input->$key !== '' && $input->$key !== []) {
                $result[$key] = json_decode(json_encode($input->$key), true);
            }
        }

        return $result;
    }

    protected function searchValueByKey($array, $key)
    {
        if (!is_array($array)) {
            return [];
        }

        if (array_key_exists($key, $array)) {
            return $array[$key];
        }

        foreach ($array as $subArray) {
            if (is_array($subArray)) {
                $result = $this->searchValueByKey($subArray, $key);
                if ($result !== []) {
                    return $result;
                }
            }
        }

        return [];
    }
}
