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

namespace Atro\Services;

use Atro\Core\Templates\Services\Base;
use Atro\Entities\ActionExecution as ActionExecutionEntity;
use Espo\ORM\Entity;

class ActionExecution extends Base
{
    protected $mandatorySelectAttributeList = ['actionId', 'status', 'statusMessage', 'listScope', 'createdCount', 'updatedCount', 'deletedCount', 'failedCount'];

    /**
     * @param ActionExecutionEntity $entity
     */
    public function prepareEntityForOutput(Entity $entity)
    {
        parent::prepareEntityForOutput($entity);

        // the created and the updated records are listed by the entity of the execution, the others by the logs
        if (!empty($entity->get('listScope'))) {
            $this->getRepository()->prepareCount($entity, 'createdCount');
            $this->getRepository()->prepareCount($entity, 'updatedCount');
        }
        $this->getRepository()->prepareCount($entity, 'deletedCount');
        $this->getRepository()->prepareCount($entity, 'failedCount');
    }

    public function putAclMetaForLink(Entity $entityFrom, string $link, Entity $entity): void
    {
        if ($entityFrom->getEntityName() !== 'Action' || $link !== 'executions') {
            parent::putAclMetaForLink($entityFrom, $link, $entity);
            return;
        }

        $this->putAclMeta($entity);

        $entity->setAvailableAction('allLogs', true);
    }
}
