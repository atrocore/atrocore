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

namespace Atro\Core;

use Atro\Core\ActionTypes\TypeInterface;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Error;
use Atro\Core\KeyValueStorages\MemoryStorage;
use Atro\Core\Utils\Metadata;
use Atro\DTOs\ActionResultDTO;
use Atro\Entities\User;
use Espo\ORM\EntityManager;
use Atro\Core\ServiceFactory;
use Atro\Core\Utils\Config;
use Espo\ORM\Entity;

class ActionManager
{
    public const TRIGGER_MANUAL = 'manual';
    public const TRIGGER_SCHEDULED_JOB = 'scheduledJob';
    public const TRIGGER_WORKFLOW = 'workflow';
    public const TRIGGER_INCOMING_WEBHOOK = 'incomingWebhook';
    public const TRIGGER_ACTION_SET = 'actionSet';

    /**
     * The flag of the action type (app.actionTypes.<type>.<flag>) that forbids every trigger.
     */
    public const TRIGGER_DISABLING_FLAGS = [
        self::TRIGGER_MANUAL           => 'manualExecutionDisabled',
        self::TRIGGER_SCHEDULED_JOB    => 'scheduledExecutionDisabled',
        self::TRIGGER_WORKFLOW         => 'workflowExecutionDisabled',
        self::TRIGGER_INCOMING_WEBHOOK => 'incomingWebhookExecutionDisabled',
        self::TRIGGER_ACTION_SET       => 'actionSetExecutionDisabled',
    ];

    protected Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    public function getExecuteAsUser(Entity $action): User
    {
        if ($action->get('executeAs') === 'system') {
            return $this->getEntityManager()->getRepository('User')->getGlobalSystemUser();
        }

        return $this->container->get('user')->getSystemUser();
    }

    public function canExecute(Entity $action, \stdClass $input): bool
    {
        return $this->getActionHandler($action)->canExecute($action, $input);
    }

    /**
     * @deprecated Use execute() that reports what happened. Kept for backward compatibility.
     */
    public function executeNow(Entity $action, \stdClass $input): bool
    {
        return $this->execute($action, $input)->toBool();
    }

    /**
     * Executes the action and reports what happened: was it executed, was the work handed over to background jobs
     * (the caller has to wait for them) and was it successful. executeNow() returns the same as a bool.
     */
    public function execute(Entity $action, \stdClass $input): ActionResultDTO
    {
        $trigger = $this->prepareTrigger($input);
        $this->checkTrigger($action, $trigger);
        if (property_exists($input, 'actionSetLinkerId')) {
            $this->checkTrigger($action, self::TRIGGER_ACTION_SET);
        }

        // a step of an action set or a webhook goes on without an inactive action, a manual execution is rejected
        if (empty($action->get('isActive'))) {
            $message = sprintf(
                $this->container->get('language')->translate('actionIsNotActive', 'exceptions', 'Action'),
                $action->get('name')
            );
            if ($trigger === self::TRIGGER_MANUAL) {
                throw new BadRequest($message);
            }

            return ActionResultDTO::skipped($message);
        }

        $actionType = $this->getActionHandler($action);

        if (property_exists($input, 'where') && $actionType->useMassActions($action, $input)) {
            $data = [
                'actionId'     => $action->get('id'),
                'sourceEntity' => $action->get('sourceEntity'),
                'where'        => $input->where,
            ];

            unset($input->where);
            foreach ($input as $key => $value) {
                if (!in_array($key, ['massAction', 'actionId'])) {
                    $data[$key] = $value;
                }
            }

            $params = [
                'action'             => 'action',
                'maxCountWithoutJob' => property_exists($input, 'actionSetLinkerId') ? 0 : $this->getConfig()->get('massUpdateMaxCountWithoutJob', 200),
                'maxChunkSize'       => $this->getConfig()->get('massUpdateMaxChunkSize', 3000),
                'minChunkSize'       => $this->getConfig()->get('massUpdateMinChunkSize', 400),
                'where'              => json_decode(json_encode($data['where']), true),
                'additionalJobData'  => $data,
            ];

            $massResult = $this->getServiceFactory()->create($action->get('sourceEntity'))->executeMassAction($params,
                function ($id) use ($action, $input) {
                    $newInput           = clone $input;
                    $newInput->entityId = $id;
                    $this->executeNow($action, $newInput);
                });

            // executeMassAction returns [$count, $errors, $sync, $job], $sync is false when the records are processed by a job
            return (is_array($massResult) && ($massResult[2] ?? true) === false) ? ActionResultDTO::queued() : ActionResultDTO::done();
        }

        if (!$this->canExecute($action, $input)) {
            return ActionResultDTO::skipped('Conditions of the action are not met.');
        }

        // prepare current user ID
        $currentUser = $this->container->get('user');
        $user        = $this->getExecuteAsUser($action);

        $userChanged = $currentUser !== $user;

        if ($userChanged) {
            $this->auth($user);
        }

        $execution = $this->getEntityManager()->getRepository('ActionExecution')->get();
        $execution->set('actionId', $action->get('id'));
        $execution->set('actionName', $action->get('name'));
        $execution->set('action', $action);

        $input->actionUser = $currentUser;
        if (empty($input->actionUserId)) {
            $input->actionUserId = $currentUser->get('id');
        }

        if ($trigger === self::TRIGGER_WORKFLOW) {
            $execution->set('type', 'workflow');
            $workflow = $this->getEntityManager()->getRepository('Workflow')->get($input->workflowData['workflow_id']);
            if (!empty($workflow)) {
                $execution->set('name', $workflow->get('name'));
                $execution->set('workflowId', $workflow->get('id'));

                if (!empty($this->getMemoryStorage()->get('importJobId'))) {
                    /** @var \Atro\Repositories\ActionExecution $actionExecutionRepo */
                    $actionExecutionRepo = $this->getEntityManager()->getRepository('ActionExecution');
                    $input->importJobId  = $this->getMemoryStorage()->get('importJobId');

                    if ($actionExecutionRepo->isWorkflowLooping($workflow->get('id'), $input)) {
                        $workflow->set('isActive', false);
                        $this->getEntityManager()->saveEntity($workflow);

                        $execution->set('status', 'failed');
                        $execution->set('payload', $this->preparePayload(clone $input));
                        $execution->set('statusMessage', 'Workflow auto-deactivated: execution loop detected.');
                        $this->getEntityManager()->saveEntity($execution);

                        if ($userChanged) {
                            $this->auth($currentUser);
                        }

                        return ActionResultDTO::failed('Workflow auto-deactivated: execution loop detected.', false);
                    }
                }
            }
        } elseif ($trigger === self::TRIGGER_INCOMING_WEBHOOK) {
            $execution->set('type', 'incomingWebhook');
            if (!empty($input->webhook)) {
                $execution->set('name', $input->webhook->get('name'));
                $execution->set('incomingWebhookId', $input->webhook->get('id'));
            }
        } elseif ($trigger === self::TRIGGER_SCHEDULED_JOB) {
            $execution->set('type', 'scheduledJob');
            $scheduledJob = null;
            if (!empty($input->scheduledJobId)) {
                $scheduledJob = $this->getEntityManager()->getRepository('ScheduledJob')->get($input->scheduledJobId);
            }
            if (!empty($scheduledJob)) {
                $execution->set('name', $scheduledJob->get('name'));
                $execution->set('scheduledJobId', $scheduledJob->get('id'));
            }
        } else {
            $execution->set('name', $action->get('name'));
            $execution->set('type', 'manual');
        }

        $execution->set('status', 'running');
        $execution->set('payload', $this->preparePayload(clone $input));
        $this->getEntityManager()->saveEntity($execution);

        // the changes made by the action are logged in its execution
        $context = $this->container->get(ActionExecutionContext::class);
        $context->enter($execution->get('id'));
        try {
            // action types that cannot report a rich result only return a bool
            $result = method_exists($actionType, 'executeWithResult')
                ? $actionType->executeWithResult($execution, $input)
                : ActionResultDTO::fromLegacy($actionType->execute($execution, $input));

            // an action type that reports that it finished without background jobs does not have to take care of
            // the status of the execution: it is done when its jobs and its pending entity actions are done
            if ($result->inBackground === false && $execution->get('status') === 'running') {
                $this->getEntityManager()->getRepository('ActionExecution')->finishIfDone($execution->get('id'));
            }
        } catch (\Throwable $e) {
            $result = ActionResultDTO::failed($e->getMessage());

            if (!($e instanceof BadRequest && $action->get('type') === 'error')) {
                $execution->set('status', 'failed');
                $execution->set('statusMessage', $e->getMessage());
                $this->getEntityManager()->saveEntity($execution);
            }
        } finally {
            $context->leave();
        }

        if ($userChanged) {
            // auth as current user again
            $this->auth($currentUser);
        }

        if (!empty($e)) {
            throw $e;
        }

        return $result;
    }

    public function isExecutionDisabled(string $actionType, string $trigger): bool
    {
        $flag = self::TRIGGER_DISABLING_FLAGS[$trigger] ?? null;

        return $flag !== null && !empty($this->getMetadata()->get(['app', 'actionTypes', $actionType, $flag]));
    }

    public function checkTrigger(Entity $action, string $trigger): void
    {
        if ($this->isExecutionDisabled((string)$action->get('type'), $trigger)) {
            $message = $this->container->get('language')
                ->translate(self::TRIGGER_DISABLING_FLAGS[$trigger], 'exceptions', 'Action');

            throw new BadRequest(sprintf($message, $action->get('name')));
        }
    }

    /**
     * The trigger the action is executed by is given by the caller. The callers that do not give it are recognized by
     * the legacy flags of the input, every other execution is a manual one.
     */
    protected function prepareTrigger(\stdClass $input): string
    {
        $triggers = [self::TRIGGER_MANUAL, self::TRIGGER_SCHEDULED_JOB, self::TRIGGER_WORKFLOW, self::TRIGGER_INCOMING_WEBHOOK];

        if (!in_array($input->trigger ?? null, $triggers, true)) {
            $input->trigger = match (true) {
                !empty($input->executedViaWorkflow) => self::TRIGGER_WORKFLOW,
                !empty($input->executedViaWebhook) => self::TRIGGER_INCOMING_WEBHOOK,
                !empty($input->executedViaScheduledJob) => self::TRIGGER_SCHEDULED_JOB,
                default => self::TRIGGER_MANUAL,
            };
        }

        return $input->trigger;
    }

    protected function preparePayload(\stdClass $input): \stdClass
    {
        foreach ($input as $key => $value) {
            $input->$key = $this->processDataRecursively($value);
        }

        return $input;
    }

    /**
     * Recursively processes the data to replace objects with their class names.
     *
     * @param mixed $data
     * @return mixed
     */
    protected function processDataRecursively(mixed $data): mixed
    {
        if (is_object($data)) {
            // Replace the object with its fully qualified class name
            return "object [" . get_class($data) . "]";
        }

        if (is_array($data)) {
            // Recursively process each element in the array
            foreach ($data as $key => $value) {
                $data[$key] = $this->processDataRecursively($value);
            }

            return $data;
        }

        // Return scalar values as-is
        return $data;
    }

    protected function auth(User $user): void
    {
        if ($user->isSystemUser()) {
            $user->set('ipAddress', $_SERVER['REMOTE_ADDR'] ?? null);
        }

        $this->getEntityManager()->setUser($user);
        $this->container->get(\Atro\Core\UserContext::class)->set($user);
    }

    protected function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    protected function getMemoryStorage(): MemoryStorage
    {
        return $this->container->get('memoryStorage');
    }

    protected function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }

    public function getServiceFactory(): ServiceFactory
    {
        return $this->container->get('serviceFactory');
    }

    protected function getConfig(): Config
    {
        return $this->container->get('config');
    }

    /**
     * The handler of the action: the class of its type, or the class chosen in the "handler" field for a custom
     * action.
     */
    public function getActionHandler(Entity $action): TypeInterface
    {
        $type = (string)$action->get('type');
        if ($type === 'custom') {
            $handler = (string)$action->getSubtype()?->get('handler');
            $className = $this->getMetadata()->get(['app', 'actionCustomHandlers', $handler, 'className']);
            if (empty($className)) {
                throw new Error("No such custom action handler '$handler'.");
            }
        } else {
            $className = $this->getMetadata()->get(['app', 'actionTypes', $type, 'className']);
            if (empty($className)) {
                throw new Error("No such action type '$type'.");
            }
        }

        return $this->container->get($className);
    }
}
