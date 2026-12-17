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

use Atro\Core\ActionTypes\AbstractBulkAction;
use Atro\Entities\ActionExecution;
use Espo\ORM\Entity;

class ResolveLink extends AbstractBulkAction
{
    private ?ActionExecution $currentExecution = null;

    public function runForEntity(Entity $entity, ActionExecution $execution): bool
    {
        $this->currentExecution = $execution;

        return parent::runForEntity($entity, $execution);
    }

    protected function processEntity(Entity $entity, Entity $log): bool
    {
        $subtype = $this->getEntityManager()->getRepository('Action')
            ->get((string)$this->currentExecution?->get('actionId'))
            ?->getSubtype();

        return $this->getServiceFactory()->create('LinkResolution')
            ->resolveContributorRecord($entity, $subtype?->get('linkResolutionId'));
    }
}
