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

namespace Atro\Core\ActionTypes;

use Atro\ConditionTypes\AbstractConditionType;
use Atro\Core\ActionManager;
use Atro\Core\Container;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Error;
use Atro\Core\ExpressionLanguage\Compiled\ActionConditionContext;
use Atro\Core\ExpressionLanguage\Compiled\CompiledActionCondition;
use Atro\Core\KeyValueStorages\MemoryStorage;
use Atro\Core\Twig\Twig;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\Metadata;
use Atro\DTOs\ActionResultDTO;
use Atro\Entities\ActionExecution;
use Atro\Repositories\Action as ActionRepository;
use Espo\ORM\EntityManager;
use Atro\Core\ServiceFactory;
use Espo\ORM\Entity;

abstract class AbstractAction implements TypeInterface
{
    protected Container $container;

    public static function getTypeLabel(): ?string
    {
        return null;
    }

    public static function getName(): ?string
    {
        return null;
    }

    public static function getDescription(): ?string
    {
        return null;
    }

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    public function useMassActions(Entity $action, \stdClass $input): bool
    {
        return true;
    }

    public function canExecute(Entity $action, \stdClass $input): bool
    {
        if ($action->get('conditionsType') === 'basic') {
            if (!empty($input->uiRecord)) {
                $sourceEntity = $this->getEntityManager()->getRepository($action->get('sourceEntity'))->get();
                $sourceEntity->set($input->uiRecord);
            } else {
                $sourceEntity = $this->getSourceEntity($action, $input);
            }
            if (empty($sourceEntity)) {
                return true;
            }
            $raw        = $action->get('conditions');
            $conditions = is_string($raw) ? @json_decode($raw, true) : @json_decode(@json_encode($raw), true);
            if (!empty($conditions)) {
                if ($sourceEntity->getEntityType() !== $action->get('sourceEntity')) {
                    return false;
                }
                return $this->container->get('condition')->check($sourceEntity, $conditions);
            }
            return true;
        }

        if ($action->get('conditionsType') === 'expression') {
            $className = ActionRepository::getCompiledExpressionFullClassName($action);
            if (!is_a($className, CompiledActionCondition::class, true)) {
                throw new Error("'$className' must be an instance of " . CompiledActionCondition::class);
            }

            $context = new ActionConditionContext(
                $this->getSourceEntity($action, $input),
                $this->getEntityManager()->getUser(),
                $input->uiRecord ?? null,
                $input->uiRecordFromName ?? null,
                $input->uiRecordFrom ?? null
            );

            return $this->container->get($className)->eval($context);
        }

        /**
         *
         * @todo Deprecated! Kept for backward compatibility
         *
         */
        if ($action->get('conditionsType') === 'script') {
            $template     = (string)($action->get('conditionsScript') ?? '');
            $templateData = [
                'entity'          => $this->getSourceEntity($action, $input),
                'triggeredEntity' => $input->triggeredEntity ?? null,
                'user'            => $this->getEntityManager()->getUser(),
                'importJobId'     => $this->container->get('memoryStorage')->get('importJobId')
            ];

            foreach (['uiRecord', 'uiRecordFrom', 'uiRecordFromName'] as $key) {
                if (!empty($input->$key)) {
                    $templateData[$key] = $input->$key;
                }
            }

            if (
                empty($templateData['triggeredEntity'])
                && property_exists($input, 'triggeredEntityType')
                && property_exists($input, 'triggeredEntityId')
            ) {
                $templateData['triggeredEntity'] = $this
                    ->getEntityManager()
                    ->getRepository($input->triggeredEntityType)
                    ->get($input->triggeredEntityId);
            }

            $res = $this->getTwig()->renderTemplate($template, $templateData, 'bool');
            if (is_string($res)) {
                throw new BadRequest('Action conditions error: ' . $res);
            }

            return $res;
        }

        $className = $this->getMetadata()->get("app.conditionsTypes.{$action->get('conditionsType')}.className");
        if ($className && is_a($className, AbstractConditionType::class, true)) {
            $input->actionEntity = $action;
            return $this->container->get($className)->proceed($input);
        }

        return true;
    }

    /**
     * Action types that do not override this method are executed through their executeNow().
     *
     * @deprecated executeNow() of an action type is deprecated, override executeWithResult() instead
     *             (and execute() as "return $this->executeWithResult(...)->toBool();").
     */
    public function execute(ActionExecution $execution, \stdClass $input): bool
    {
        // for backward compatibility
        if (method_exists($this, 'executeNow')) {
            $res = $this->executeNow($execution->get('action'), $input);

            $execution->set('status', 'done');
            $this->getEntityManager()->saveEntity($execution);

            return $res;
        }

        return true;
    }

    /**
     * Executes the action and reports what happened (executed or not, handed over to background jobs or not, success).
     *
     * An action type reports it by overriding this method (and implementing execute() as
     * "return $this->executeWithResult(...)->toBool();"). Every other action type reports only a bool,
     * it is wrapped and "in background" stays unknown (null).
     */
    public function executeWithResult(ActionExecution $execution, \stdClass $input): ActionResultDTO
    {
        return ActionResultDTO::fromLegacy($this->execute($execution, $input));
    }

    /**
     * The execution is done when its jobs and its pending entity actions are done.
     */
    protected function markExecutionDone(ActionExecution $execution): void
    {
        // the fake execution (see createFakeExecution()) is never saved
        if ($execution->isNew()) {
            $execution->set('status', 'done');
            return;
        }

        $this->getEntityManager()->getRepository('ActionExecution')->finishIfDone($execution->get('id'));
    }

    /**
     * A not saved execution for the code that calls an action type directly (deprecated executeNow()).
     */
    protected function createFakeExecution(Entity $action): ActionExecution
    {
        $execution = $this->getEntityManager()->getRepository('ActionExecution')->get();
        $execution->set('action', $action);

        return $execution;
    }

    public function getSourceEntity($action, \stdClass $input): ?Entity
    {
        $sourceEntity = null;
        if (!empty($input->sourceEntity)) {
            $sourceEntity = $input->sourceEntity;
        } elseif (!empty($action->get('sourceEntity')) && property_exists($input, 'entityId')) {
            $sourceEntity = $this->getEntityManager()->getRepository($action->get('sourceEntity'))->get($input->entityId);
        } elseif (!empty($input->triggeredEntity)) {
            $sourceEntity = $input->triggeredEntity;
        } elseif (property_exists($input, 'triggeredEntityType') && property_exists($input, 'triggeredEntityId')) {
            $sourceEntity = $this->getEntityManager()->getRepository($input->triggeredEntityType)->get($input->triggeredEntityId);
        }

        return $sourceEntity;
    }

    protected function getWhere(Entity $action): ?array
    {
        if (!empty($action->get('data')->where)) {
            return json_decode(json_encode($action->get('data')->where), true);
        }
        return null;
    }

    public function getServiceFactory(): ServiceFactory
    {
        return $this->container->get('serviceFactory');
    }

    protected function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    protected function getTwig(): Twig
    {
        return $this->container->get('twig');
    }

    protected function getConfig(): Config
    {
        return $this->container->get('config');
    }

    protected function getMemoryStorage(): MemoryStorage
    {
        return $this->container->get('memoryStorage');
    }

    protected function getActionManager(): ActionManager
    {
        return $this->container->get('actionManager');
    }

    /**
     * The records of the entity cannot be handled by the action if the relevant action is disabled for the entity, e.g. via "createDisabled"
     *
     * @param Entity $action
     * @param string $entityType
     * @param array  $flags e.g. ['createDisabled']
     *
     * @return void
     * @throws BadRequest
     */
    protected function validateEntityActionsEnabled(Entity $action, string $entityType, array $flags): void
    {
        foreach ($flags as $flag) {
            if (empty($this->getMetadata()->get(['scopes', $entityType, $flag]))) {
                continue;
            }

            $language = $this->container->get('language');

            throw new BadRequest(
                sprintf(
                    $language->translate('actionTypeDisabledForTargetEntity', 'exceptions', 'Action'),
                    $language->translateOption((string)$action->get('type'), 'type', 'Action'),
                    $language->translate($entityType, 'scopeNames')
                )
            );
        }
    }

    protected function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }
}