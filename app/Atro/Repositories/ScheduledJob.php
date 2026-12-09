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

namespace Atro\Repositories;

use Atro\Core\ActionManager;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Templates\Repositories\Base;
use Espo\ORM\Entity;

class ScheduledJob extends Base
{
    protected function beforeSave(Entity $entity, array $options = [])
    {
        if (!empty($entity->get('actionId'))) {
            $action = $this->getEntityManager()->getEntity('Action', $entity->get('actionId'));
            if (!empty($action) && !empty($this->getMetadata()->get("app.actionTypes.{$action->get('type')}.forEditModeOnly"))) {
                throw new BadRequest(
                    sprintf(
                        $this->container->get('language')->translate('forEditModeOnly', 'exceptions', 'Action'),
                        $action->get('name')
                    )
                );
            }

            if (!empty($action)) {
                $this->container->get('actionManager')->checkTrigger($action, ActionManager::TRIGGER_SCHEDULED_JOB);
            }
        }

        parent::beforeSave($entity, $options);
    }

    /**
     * A pending job is created for the next run: it is not executed once the scheduled job is deactivated or its
     * schedule is changed.
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        if (
            !$entity->isNew()
            && (
                ($entity->isAttributeChanged('isActive') && empty($entity->get('isActive')))
                || $entity->isAttributeChanged('scheduling')
            )
        ) {
            $this->getEntityManager()->getRepository('Job')->cancelPendingJobsOfScheduledJobs([$entity->get('id')]);
        }
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $this->getEntityManager()->getRepository('Job')->cancelPendingJobsOfScheduledJobs([$entity->get('id')]);
    }

    public function getIdsByAction(string $actionId): array
    {
        return array_column($this->select(['id'])->where(['actionId' => $actionId])->find()->toArray(), 'id');
    }

    public function getNamesByAction(string $actionId): array
    {
        return array_column($this->select(['name'])->where(['actionId' => $actionId])->find()->toArray(), 'name');
    }
}
