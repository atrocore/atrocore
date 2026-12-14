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

namespace Atro\Services;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\Templates\Services\ReferenceData;
use Atro\Core\Twig\Twig;
use Atro\Core\Utils\LinkWhereRenderer;
use Espo\ORM\Entity;
use Espo\ORM\Entity as OrmEntity;
use Espo\ORM\EntityCollection;

class EntityField extends ReferenceData
{
    public function updateEntity(string $id, \stdClass $data): bool
    {
        $field = $this->getRepository()->get($id);
        if (!empty($field) && $this->getMetadata()->get("entityDefs.{$field->get('entityId')}.fields.{$field->get('code')}.customizable") === false) {
            throw new Forbidden();
        }

        return parent::updateEntity($id, $data);
    }

    public function deleteEntity(string $id): bool
    {
        if ($this->entityType !== 'EntityField') {
            return $this->getServiceFactory()->create('EntityField')->deleteEntity($id);
        }

        return parent::deleteEntity($id);
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    public function prepareFieldWhere(string $id, string $recordId, ?array $uiRecord = null): array
    {
        $field = $this->getRepository()->get($id);
        if (!empty($field)) {
            return $this->prepareFieldWhereByEntityAndField((string)$field->get('entityId'), (string)$field->get('code'), $recordId, $uiRecord);
        }

        $parts = explode('_', $id, 2);
        if (count($parts) !== 2) {
            throw new NotFound();
        }

        $type = $this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', 'type', 'default']);
        if (empty($type) || $this->getMetadata()->get(['entityDefs', $parts[0], 'fields', $parts[1], 'type']) !== $type) {
            throw new NotFound();
        }

        return $this->prepareFieldWhereByEntityAndField($parts[0], $parts[1], $recordId, $uiRecord);
    }

    public function prepareFieldWhereByEntityAndField(string $entityName, string $fieldCode, string $recordId, ?array $uiRecord = null): array
    {
        if (!$this->getAcl()->check($entityName, 'read')) {
            throw new Forbidden();
        }

        $forbiddenFields = $this->getAcl()->getScopeForbiddenFieldList($entityName, 'read');
        if (in_array($fieldCode, $forbiddenFields, true)) {
            throw new Forbidden();
        }

        $where = $this->getMetadata()->get(['entityDefs', $entityName, 'fields', $fieldCode, 'where']) ?? [];

        if (empty($where) || ($recordId === '' && $uiRecord === null)) {
            return $where;
        }

        $repository = $this->getEntityManager()->getRepository($entityName);

        if ($recordId !== '') {
            $record = $repository->get($recordId);
            if (empty($record)) {
                throw new NotFound();
            }

            if (!$this->getAcl()->checkEntity($record, 'read')) {
                throw new Forbidden();
            }
        } else {
            $record = $repository->get();
        }

        return (new LinkWhereRenderer($this->twig()))->render($where, $record, $uiRecord);
    }

    public function updateOptionCode(string $id, string $oldValue, string $newValue): bool
    {
        return $this->getRepository()->updateOptionCode($id, $oldValue, $newValue);
    }

    public function resetToDefault(string $id): bool
    {
        $entity = $this->getRepository()->get($id);
        if (empty($entity)) {
            throw new NotFound();
        }

        if (!empty($entity->get('isCustom'))) {
            throw new BadRequest(sprintf($this->container->get('language')->translate('customFieldCannotBeReset', 'exceptions', 'EntityField'), $entity->get('code')));
        }

        $this->getRepository()->resetToDefault($entity);

        return true;
    }

    public function prepareCollectionForOutput(EntityCollection $collection, array $selectParams = []): void
    {
        parent::prepareCollectionForOutput($collection, $selectParams);

        foreach ($collection as $entity) {
            $entity->_collectionPrepared = true;
        }
    }

    public function prepareEntityForOutput(Entity $entity)
    {
        parent::prepareEntityForOutput($entity);

        $main = $this->getEntityManager()->getRepository('Entity')->get($entity->get('entityId'));
        if (!empty($main)) {
            $entity->set('entityData', $main->toArray());
            $entity->set('entityContainsPersonalData', $this->getRepository()->containsPersonalData($entity));
        }
        if (empty($entity->_collectionPrepared)) {
            $this->prepareFileTypesField($entity);
            $this->prepareDefaultField($entity);
        }

        $entity->set('customizable', true);
        if ($this->getMetadata()->get("scopes.{$entity->get('entityId')}.customizable") === false) {
            $entity->set('customizable', false);
        }

        if ($this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.fields.{$entity->get('code')}.customizable") === false) {
            $entity->set('customizable', false);
            $entity->setAvailableAction('edit', false);
        }

        $entityId        = $entity->get('entityId');
        $primaryEntityId = $this->getMetadata()->get("scopes.$entityId.primaryEntityId");
        if (!empty($primaryEntityId)
            && !empty($this->getMetadata()->get("entityDefs.$primaryEntityId.fields.{$entity->get('code')}.type"))
        ) {
            if ($entity->get('isCustom')) {
                $entity->set('isCustom', false);
                $entity->setAvailableAction('delete', false);
            }
            $entity->setAvailableAction('edit', false);
        }
    }

    public function putAclMeta(OrmEntity $entity): void
    {
        parent::putAclMeta($entity);

        $isCustom = !empty($entity->get('isCustom'));
        $isCustomEntity = !empty($this->getMetadata()->get(['scopes', $entity->get('entityId'), 'isCustom']));

        $entity->setAvailableAction('resetToDefault', !$isCustom && !$isCustomEntity);
        if (!$isCustom) {
            $entity->setAvailableAction('delete', false);
        }

        if ($entity->get('code') === 'id') {
            $entity->setAvailableAction('edit', false);
            $entity->setAvailableAction('resetToDefault', false);
        }
    }

    public function putAclMetaForLink(OrmEntity $entityFrom, string $link, OrmEntity $entity): void
    {
        $entityName = $entityFrom->getEntityName();
        $isEntity = $entityName === 'Entity' || $this->getMetadata()->get(['scopes', $entityName, 'supertypeId']) === 'Entity';
        if (!$isEntity || $link !== 'fields') {
            parent::putAclMetaForLink($entityFrom, $link, $entity);
            return;
        }

        $this->putAclMeta($entity);
    }

    protected function prepareFileTypesField(Entity $entity): void
    {
        if (empty($entity->get('fileTypes'))) {
            return;
        }

        $fileTypes = $this->getEntityManager()->getRepository('FileType')
            ->where(['id' => $entity->get('fileTypes')])
            ->find();

        $fileTypesNames = [];
        foreach ($fileTypes as $fileType) {
            $fileTypesNames[$fileType->get('id')] = $fileType->get('name');
        }
        $entity->set('fileTypesNames', $fileTypesNames);
    }

    protected function prepareDefaultField(Entity $entity): void
    {
        if (!empty($id = $entity->get('defaultUnitId'))) {
            $unit = $this->getEntityManager()->getRepository('Unit')->get($id);
            $entity->set('defaultUnitName', empty($unit) ? null : $unit->get('name'));
        }

        $foreignEntity = null;
        switch ($entity->get('type')) {
            case 'link':
            case 'linkMultiple':
                $foreignEntity = $entity->get('foreignEntityId');
                break;
            case 'measure':
                $foreignEntity = 'Unit';
                break;
            case 'file':
                $foreignEntity = 'File';
                break;
        }

        if (empty($foreignEntity)) {
            return;
        }

        $repository = $this->getEntityManager()->getRepository($foreignEntity);
        if (!empty($ids = $entity->get('defaultIds'))) {
            $defaultNames = [];
            foreach ($repository->where(['id' => $ids])->find() as $foreign) {
                $defaultNames[$foreign->get('id')] = $foreign->get('name');
            }
            $entity->set('defaultNames', $defaultNames);
        } elseif (!empty($id = $entity->get('defaultId')) && !empty($foreign = $repository->get($id))) {
            $entity->set('defaultName', $foreign->get('name'));
        }
    }

    protected function getFieldsThatConflict(Entity $entity, \stdClass $data): array
    {
        return [];
    }

    protected function twig(): Twig
    {
        return $this->container->get('twig');
    }
}
