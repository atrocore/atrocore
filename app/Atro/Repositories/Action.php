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

namespace Atro\Repositories;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\ExpressionLanguage\Compiled\CompiledExpression;
use Atro\Core\Templates\Repositories\Base;
use Atro\Core\DataManager;
use Atro\Entities\Action as ActionEntity;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Espo\ORM\Entity;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\SyntaxError;

class Action extends Base
{
    public const array CONDITIONS_EXPRESSION_NAMES = ['entity', 'user', 'uiRecord', 'uiRecordFromName', 'uiRecordFrom'];

    public const string CONDITIONS_EXPRESSION_NAMESPACE = 'Compiled\\Condition';

    public static function getCompiledExpressionClassName(ActionEntity $action): string
    {
        return 'A' . md5($action->id);
    }

    public static function getCompiledExpressionFullClassName(ActionEntity $action): string
    {
        return self::CONDITIONS_EXPRESSION_NAMESPACE . '\\' . self::getCompiledExpressionClassName($action);
    }

    /**
     * The action types with the unique key (app.actionTypes.<type>.uniqueKey) have one action per system: the key is
     * stored in the unique column of the action, a deleted action does not keep it.
     */
    public function restore(string $id)
    {
        $action = $this->where(['id' => $id])->findOne(['withDeleted' => true]);
        $uniqueKey = empty($action) ? null : $this->getUniqueKey((string)$action->get('type'));
        if ($uniqueKey === null) {
            return parent::restore($id);
        }

        $this->updateUniqueKey($id, $uniqueKey);

        try {
            $result = parent::restore($id);
        } catch (\Throwable $e) {
            $this->updateUniqueKey($id, null);

            if ($e instanceof UniqueConstraintViolationException) {
                throw new BadRequest($this->getUniqueKeyExistsMessage((string)$action->get('type')));
            }

            throw $e;
        }

        return $result;
    }

    public function getUniqueKey(string $type): ?string
    {
        $uniqueKey = $this->getMetadata()->get(['app', 'actionTypes', $type, 'uniqueKey']);

        return empty($uniqueKey) ? null : (string)$uniqueKey;
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        parent::beforeSave($entity, $options);

        $this->validateConditionsExpression($entity);

        $entity->set('uniqueKey', $this->getUniqueKey((string)$entity->get('type')));
        if ($entity->isNew() && $entity->get('uniqueKey') !== null) {
            $exists = $this
                ->select(['id'])
                ->where(['uniqueKey' => $entity->get('uniqueKey')])
                ->findOne();

            if (!empty($exists)) {
                throw new BadRequest($this->getUniqueKeyExistsMessage((string)$entity->get('type')));
            }
        }
    }

    protected function afterSave(Entity $entity, array $options = [])
    {
        $this->deleteCacheFile();

        parent::afterSave($entity, $options);

        $this->saveConditionsExpression($entity);

        if ($entity->isAttributeChanged('isActive')) {
            $this->syncReportingEnabled($entity, (bool)$entity->get('isActive'));

            if (!$entity->isNew() && empty($entity->get('isActive'))) {
                $scheduledJobIds = $this->getEntityManager()->getRepository('ScheduledJob')->getIdsByAction($entity->get('id'));
                $this->getEntityManager()->getRepository('Job')->cancelPendingJobsOfScheduledJobs($scheduledJobIds);
            }
        }
    }

    protected function beforeRemove(Entity $entity, array $options = [])
    {
        $scheduledJobNames = $this->getEntityManager()->getRepository('ScheduledJob')->getNamesByAction($entity->get('id'));
        if (!empty($scheduledJobNames)) {
            throw new BadRequest(sprintf(
                $this->container->get('language')->translate('actionIsUsedByScheduledJobs', 'exceptions', 'Action'),
                $entity->get('name'),
                implode(', ', $scheduledJobNames)
            ));
        }

        parent::beforeRemove($entity, $options);

        $entity->set('uniqueKey', null);
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        $this->deleteCacheFile();

        parent::afterRemove($entity, $options);

        $this->deleteConditionsExpression($entity);

        $this->syncReportingEnabled($entity, false);
    }

    protected function afterRestore($entity)
    {
        parent::afterRestore($entity);

        $this->syncReportingEnabled($entity, (bool)$entity->get('isActive'));
    }

    protected function updateUniqueKey(string $id, ?string $uniqueKey): void
    {
        $this->getConnection()->createQueryBuilder()
            ->update($this->getConnection()->quoteIdentifier('action'))
            ->set('unique_key', ':uniqueKey')
            ->where('id = :id')
            ->setParameter('uniqueKey', $uniqueKey)
            ->setParameter('id', $id)
            ->executeStatement();
    }

    protected function getUniqueKeyExistsMessage(string $type): string
    {
        $language = $this->container->get('language');

        return sprintf(
            $language->translate('uniqueActionTypeExists', 'exceptions', 'Action'),
            $language->translateOption($type, 'type', 'Action')
        );
    }

    /**
     * The anonymous error reports are collected while the action that sends them is active.
     */
    protected function syncReportingEnabled(Entity $action, bool $enabled): void
    {
        if ($action->get('type') !== 'sendReports') {
            return;
        }

        $this->getConfig()->set('reportingEnabled', $enabled);
        $this->getConfig()->save();
    }

    public function deleteCacheFile(): void
    {
        if (empty($this->getMemoryStorage()->get('importJobId'))) {
            $file = DataManager::CACHE_DIR_PATH . '/dynamic_action.json';
            if (file_exists($file)) {
                unlink($file);
            }

            $this->getConfig()->remove('cacheTimestamp');
            $this->getConfig()->save();

            DataManager::pushPublicData('dataTimestamp', (new \DateTime())->getTimestamp());
        }
    }

    protected function validateConditionsExpression(ActionEntity $action): void
    {
        if ($action->get('conditionsType') === 'expression' && $action->isAttributeChanged('conditionsExpression')) {
            if (empty($action->get('conditionsExpression'))) {
                throw new BadRequest($this->translateException('expressionCannotBeEmpty'));
            }

            try {
                $this->getExpressionLanguage()->lint($action->get('conditionsExpression'), self::CONDITIONS_EXPRESSION_NAMES);
            } catch (SyntaxError $e) {
                throw new BadRequest($e->getMessage());
            }
        }
    }

    protected function saveConditionsExpression(ActionEntity $action): void
    {
        if ($action->get('conditionsType') === 'expression' && $action->isAttributeChanged('conditionsExpression')) {
            $expression = $action->get('conditionsExpression');

            $code = $this->getExpressionLanguage()->compile($action->get('conditionsExpression'), self::CONDITIONS_EXPRESSION_NAMES);
            $namespace = self::CONDITIONS_EXPRESSION_NAMESPACE;
            $className = self::getCompiledExpressionClassName($action);

            $literal = var_export($expression, true);

            $prelude = [];
            foreach (self::CONDITIONS_EXPRESSION_NAMES as $name) {
                if (preg_match('/\$' . preg_quote($name, '/') . '\b/', $code) === 1) {
                    $prelude[] = sprintf('        $%s = $context->%s;', $name, $name);
                }
            }
            $prelude = implode("\n", $prelude);

            $php = <<<PHP
    <?php

    namespace {$namespace};

    /**
     * GENERATED — do not edit. Regenerated from expression() below.
     */
    final class {$className} implements \\Atro\\Core\\ExpressionLanguage\\Compiled\CompiledActionCondition
    {
        public static function expression(): string
        {
            return {$literal};
        }

        public function eval(\\Atro\\Core\\ExpressionLanguage\\Compiled\\ActionConditionContext \$context): bool
        {
    {$prelude}

            return (bool) ({$code});
        }
    }

    PHP;

            $dir = 'data/custom-code/' . str_replace('\\', '/', $namespace);

            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            $file = $dir . '/' . $className . '.php';
            $tmp = $file . '.' . getmypid() . '.tmp';

            file_put_contents($tmp, $php);
            rename($tmp, $file);
        }
    }

    protected function deleteConditionsExpression(ActionEntity $action): void
    {
        $fileName = 'data/custom-code/' . str_replace('\\', '/', self::getCompiledExpressionFullClassName($action)) . '.php';
        if (file_exists($fileName)) {
            unlink($fileName);
        }
    }

    /**
     * @param ActionEntity $entity
     *
     * @return void
     */
    protected function afterEntityPopulated(Entity $entity): void
    {
        if (!$entity->isNew() && $entity->get('conditionsType') === 'expression') {
            $className = self::getCompiledExpressionFullClassName($entity);
            if (class_exists($className) && is_a($className, CompiledExpression::class, true)) {
                $expression = $className::expression();

                $entity->set('conditionsExpression', $expression);
                // the field is not storable, so it has to be marked as fetched to stay unchanged until really edited
                $entity->setFetched('conditionsExpression', $expression);
            }
        }
    }

    protected function getExpressionLanguage(): ExpressionLanguage
    {
        return $this->container->get('expressionLanguage');
    }
}
