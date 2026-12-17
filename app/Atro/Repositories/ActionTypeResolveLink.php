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
use Espo\ORM\Entity;

class ActionTypeResolveLink extends AbstractActionType
{
    protected function beforeSave(Entity $entity, array $options = [])
    {
        $this->prepareSourceEntity($entity);

        $entity->set('searchEntity', $entity->get('sourceEntity'));

        parent::beforeSave($entity, $options);
    }

    protected function prepareSourceEntity(Entity $entity): void
    {
        $sourceEntity = $entity->get('sourceEntity');
        if (empty($sourceEntity)) {
            throw new BadRequest($this->translateException('sourceEntityIsRequired'));
        }

        if (empty($this->getMetadata()->get(['scopes', $sourceEntity, 'linkResolutionContributorOf']))) {
            throw new BadRequest(sprintf($this->translateException('sourceEntityIsNotContributor'), $sourceEntity));
        }

        $linkResolutionId = $entity->get('linkResolutionId');
        if (empty($linkResolutionId)) {
            return;
        }

        $contributorEntity = $this->getMetadata()->get(['app', 'linkResolutions', $linkResolutionId, 'contributorEntity']);
        if (empty($contributorEntity)) {
            throw new BadRequest($this->translateException('linkResolutionIsNotValid'));
        }

        if ($contributorEntity !== $sourceEntity) {
            throw new BadRequest(sprintf($this->translateException('linkResolutionOfAnotherContributor'), $contributorEntity));
        }
    }
}
