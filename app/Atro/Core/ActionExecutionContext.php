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

namespace Atro\Core;

use Atro\Core\Exceptions\NotModified;
use Espo\ORM\EntityManager;

/**
 * The Action Execution that the changes made now belong to: the execution of an action, of a job or of a pending
 * entity action. A handler of the API that changes a record starts the manual execution: it is created with the first
 * change.
 *
 * An execution created while a job is executed belongs to the job: it is finished when the job fails or is canceled,
 * also when the process of the job has died. An execution created by a process without a job is finished on a fatal
 * error of the process.
 */
class ActionExecutionContext
{
    protected array $stack = [];

    protected ?string $manualName = null;

    protected ?string $manualEntityName = null;

    protected ?string $manualExecutionId = null;

    protected ?string $jobId = null;

    protected array $createdIds = [];

    protected bool $shutdownRegistered = false;

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * The changes made until finish() belong to the manual execution.
     */
    public function start(string $name, string $entityName): void
    {
        $this->manualName = $name;
        $this->manualEntityName = $entityName;
        $this->manualExecutionId = null;
    }

    /**
     * If nothing has been changed, the manual execution has failed, otherwise the error is logged.
     */
    public function fail(\Throwable $e): void
    {
        if ($this->manualName === null || $e instanceof NotModified) {
            return;
        }

        // the execution created within a rolled back transaction does not exist
        if ($this->manualExecutionId !== null && empty($this->getEntityManager()->getRepository('ActionExecution')->get($this->manualExecutionId))) {
            $this->manualExecutionId = null;
        }

        if ($this->manualExecutionId === null) {
            $this->manualExecutionId = $this->createManualExecution('failed', $e->getMessage());
            return;
        }

        $this->log('error', $this->manualEntityName, null, $e->getMessage(), $this->manualExecutionId);
    }

    /**
     * The manual execution is done when its jobs and its pending entity actions are done.
     */
    public function finish(): void
    {
        if ($this->manualExecutionId !== null) {
            $this->getEntityManager()->getRepository('ActionExecution')->finishIfDone($this->manualExecutionId);
        }

        $this->manualName = null;
        $this->manualEntityName = null;
        $this->manualExecutionId = null;
    }

    /**
     * The changes made until leave() belong to the execution, also when it is null: they are not logged then.
     */
    public function enter(?string $actionExecutionId): void
    {
        $this->stack[] = $actionExecutionId;
    }

    public function leave(): void
    {
        array_pop($this->stack);
    }

    public function getId(): ?string
    {
        if (!empty($this->stack)) {
            return $this->stack[array_key_last($this->stack)];
        }

        if ($this->manualName !== null && $this->manualExecutionId === null) {
            $this->manualExecutionId = $this->createManualExecution('running', null);
        }

        return $this->manualExecutionId;
    }

    /**
     * Logs the change in the current execution or in the given one.
     */
    public function log(string $type, ?string $entityName, ?string $entityId, ?string $message = null, ?string $actionExecutionId = null): void
    {
        $actionExecutionId = $actionExecutionId ?? $this->getId();
        if ($actionExecutionId === null) {
            return;
        }

        $log = $this->getEntityManager()->getRepository('ActionExecutionLog')->get();
        $log->set([
            'actionExecutionId' => $actionExecutionId,
            'type'              => $type,
            'entityName'        => $entityName,
            'entityId'          => $entityId,
            'message'           => $message,
        ]);
        $this->getEntityManager()->saveEntity($log);
    }

    /**
     * The job being executed by the process.
     */
    public function setJobId(?string $jobId): void
    {
        $this->jobId = $jobId;
    }

    public function getJobId(): ?string
    {
        return $this->jobId;
    }

    /**
     * The execution is created by the process: it is finished on a fatal error of the process.
     */
    public function registerExecution(string $id): void
    {
        $this->createdIds[$id] = true;

        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function([$this, 'finishOnFatalError']);
        }
    }

    /**
     * The executions that the process has created and has not left are finished with the error, the changes of the
     * transaction that was open are rolled back. The executions of a job are finished when the job is failed.
     */
    public function finishOnFatalError(): void
    {
        $error = error_get_last();
        if (
            $this->jobId !== null
            || empty($error)
            || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)
        ) {
            return;
        }

        $ids = [];
        foreach (array_merge($this->stack, [$this->manualExecutionId]) as $id) {
            if ($id !== null && isset($this->createdIds[$id])) {
                $ids[$id] = $id;
            }
        }

        if (empty($ids)) {
            return;
        }

        try {
            $connection = $this->container->get('connection');
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            $repository = $this->getEntityManager()->getRepository('ActionExecution');
            foreach ($ids as $id) {
                $execution = $repository->get($id);
                if (empty($execution) || $execution->get('status') !== 'running') {
                    continue;
                }

                $this->log('error', null, null, $error['message'], $id);
                $repository->finishIfDone($id);
            }
        } catch (\Throwable $e) {
            $GLOBALS['log']->error('The action executions are not finished on the fatal error: ' . $e->getMessage());
        }
    }

    protected function createManualExecution(string $status, ?string $message): string
    {
        $execution = $this->getEntityManager()->getRepository('ActionExecution')->get();
        $execution->set([
            'name'          => $this->manualName,
            'type'          => 'manual',
            'status'        => $status,
            'statusMessage' => $message,
            'listScope'     => $this->manualEntityName,
        ]);
        $this->getEntityManager()->saveEntity($execution);

        return $execution->get('id');
    }

    protected function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }
}
