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
use Atro\Core\Exceptions\NotUnique;
use Atro\Core\Templates\Repositories\Base;
use Espo\Core\AclManager;
use Espo\ORM\Entity;

class RoleScope extends Base
{
    public function beforeSave(Entity $entity, array $options = [])
    {
        $actions = Role::ACTIONS;

        if (empty($entity->get('hasAccess'))) {
            foreach ($actions as $action) {
                $entity->set("{$action}Action", null);
            }
        } else {
            $scope = $entity->get('name');
            $aclActionList = $this->getMetadata()->get("scopes.$scope.aclActionList");

            if (is_array($aclActionList)) {
                foreach ($actions as $action) {
                    if (!in_array($action, $aclActionList)) {
                        $entity->set("{$action}Action", null);
                    }
                }
            }

            if ($this->getMetadata()->get("scopes.$scope.streamDisabled")) {
                $entity->set("streamAction", null);
            }
        }

        if ($entity->get('readAction') === 'no') {
            foreach ($actions as $action) {
                if ($action !== 'read') {
                    $entity->set("{$action}Action", 'no');
                }
            }
        }

        if ($entity->isNew()) {
            $exists = $this
                ->where([
                    'roleId' => $entity->get('roleId'),
                    'name'   => $entity->get('name')
                ])
                ->findOne();

            if (!empty($exists)) {
                $fieldName = $this->getLanguage()->translate('name', 'fields', 'RoleScope');
                $message = $this->getLanguage()->translate('notUniqueRecordField', 'exceptions');
                throw new NotUnique(sprintf($message, $fieldName));
            }
        }

        if (empty($this->getMetadata()->get("scopes.{$entity->get('name')}.hasAttribute"))) {
            $entity->set('createAttributeValueAction', null);
            $entity->set('deleteAttributeValueAction', null);
        }

        foreach (['create', 'edit', 'delete'] as $action) {
            $attribute = "{$action}Action";

            if (!$entity->isAttributeChanged($attribute) || in_array($entity->get($attribute), [null, 'no'], true)) {
                continue;
            }

            if (empty($this->getMetadata()->get(['scopes', $entity->get('name'), "{$action}Disabled"]))) {
                continue;
            }

            // the records of a supertype are created via its subtypes, which have the access rights of the supertype
            if ($action === 'create' && !empty($this->getMetadata()->get(['scopes', $entity->get('name'), 'hasSubtypes']))) {
                continue;
            }

            throw new BadRequest(
                sprintf(
                    $this->getLanguage()->translate('roleScopeActionDisabled', 'exceptions', 'RoleScope'),
                    $this->getLanguage()->translate($attribute, 'fields', 'RoleScope'),
                    $this->getLanguage()->translate($entity->get('name'), 'scopeNames')
                )
            );
        }

        parent::beforeSave($entity, $options);
    }

    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        $this
            ->getAclManager()
            ->clearAclCache();
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $this
            ->getAclManager()
            ->clearAclCache();
    }

    protected function getAclManager(): AclManager
    {
        return $this->container->get('aclManager');
    }
}
