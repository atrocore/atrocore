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
use Atro\Core\Exceptions\Forbidden;
use Atro\Jobs\UpdateCurrencyExchangeViaECB;
use Doctrine\DBAL\ParameterType;
use Atro\Core\Templates\Repositories\Base;
use Atro\Core\Utils\Util;
use Espo\ORM\Entity;

class Unit extends Base
{
    /**
     * @inheritDoc
     */
    protected function beforeSave(Entity $entity, array $options = [])
    {
        if ($entity->get('code') === '') {
            $entity->set('code', null);
        }

        if ($entity->get('multiplier') == 0) {
            throw new BadRequest($this->getLanguage()->translate('multiplierCannotBeZero', 'exceptions', 'Unit'));
        }

        if (!$entity->isNew() && $entity->isAttributeChanged('measure')) {
            throw new Forbidden();
        }

        // default disabling
        if (empty($options['cascadeChange']) && $entity->getFetched('isMain') === true && $entity->get('isMain') === false) {
            $unit = $this
                ->select(['id'])
                ->where(['measureId' => $entity->get('measureId'), 'isMain' => true, 'id!=' => $entity->get('id')])
                ->findOne();

            if (empty($unit)) {
                throw new BadRequest($this->container->get('language')->translate('defaultIsRequired', 'exceptions', 'Unit'));
            }
        }

        if ($entity->isNew()) {
            if ($entity->get('isMain') && !empty($this->where(['measureId' => $entity->get('measureId'), 'isMain' => true])->findOne())) {
                $entity->set('isMain', false);
            }

            if (empty($this->where(['measureId' => $entity->get('measureId')])->findOne())) {
                $entity->set('isMain', true);
                $entity->set('multiplier', 1);
            }
        }

        parent::beforeSave($entity, $options);

        // recalculate multiplier
        if ($entity->getFetched('isMain') === false && $entity->get('isMain') === true && !empty($entity->getFetched('multiplier'))) {
            $k = 1 / $entity->getFetched('multiplier');
            foreach ($this->where(['measureId' => $entity->get('measureId'), 'id!=' => $entity->get('id')])->find() as $unit) {
                $unit->set('multiplier', round($k * $unit->get('multiplier'), 4));
                $unit->set('isMain', false);
                $this->getEntityManager()->saveEntity($unit, ['cascadeChange' => true]);
            }
            $entity->set('multiplier', 1);
        }
    }

    protected function beforeRemove(Entity $entity, array $options = [])
    {
        $this->validateBeforeRemove($entity);

        if (empty($options['skipIsMainValidation'])) {
            if ($entity->get('isMain')) {
                throw new BadRequest($this->container->get('language')->translate('defaultIsRequired', 'exceptions', 'Unit'));
            }
        }

        parent::beforeRemove($entity, $options);
    }

    public function validateBeforeRemove(Entity $entity): void
    {
        foreach ($this->getMetadata()->get(['entityDefs']) as $entityName => $entityDefs) {
            if (empty($entityDefs['fields'])) {
                continue;
            }
            foreach ($entityDefs['fields'] as $field => $fieldDef) {
                if (
                    empty($fieldDef['notStorable'])
                    && empty($fieldDef['unitIdField'])
                    && empty($fieldDef['combinedField'])
                    && !empty($fieldDef['type'])
                    && !empty($fieldDef['measureId'])
                    && $fieldDef['measureId'] === $entity->get('measureId')
                ) {
                    $column = $fieldDef['type'] === 'measure'
                        ? Util::toUnderScore($field)
                        : Util::toUnderScore($fieldDef['mainField'] ?? $field) . '_unit_id';
                    $record = $this->getDbal()->createQueryBuilder()
                        ->select('t.*')
                        ->from($this->getDbal()->quoteIdentifier(Util::toUnderScore(lcfirst($entityName))), 't')
                        ->where("t.$column = :unitId")
                        ->andWhere('t.deleted = :false')
                        ->setParameter('unitId', $entity->get('id'))
                        ->setParameter('false', false, ParameterType::BOOLEAN)
                        ->fetchAssociative();

                    if (!empty($record)) {
                        throw new BadRequest(
                            sprintf(
                                $this->getLanguage()->translate('unitIsUsed', 'exceptions', 'Unit'),
                                $entity->get('name'),
                                $this->getLanguage()->translate($fieldDef['mainField'] ?? $field, 'fields', $entityName),
                                $entityName,
                                $record['name'] ?? $record['id']
                            )
                        );
                    }
                }
            }
        }

        foreach ($this->getMetadata()->get(['scopes']) as $entityName => $defs) {
            if (empty($defs['hasAttribute'])) {
                continue;
            }

            $tableName = Util::toUnderScore(lcfirst($entityName));

            $av = $this->getDbal()->createQueryBuilder()
                ->select("av.{$tableName}_id AS record_id, a.id AS attribute_id, a.name AS attribute_name")
                ->from($this->getDbal()->quoteIdentifier("{$tableName}_attribute_value"), 'av')
                ->leftJoin('av', $this->getDbal()->quoteIdentifier('attribute'), 'a', 'a.id = av.attribute_id')
                ->where('av.reference_value = :unitId')
                ->setParameter('unitId', $entity->get('id'))
                ->fetchAssociative();

            if (!empty($av)) {
                $record = $this->getEntityManager()->getEntity($entityName, $av['record_id']);
                throw new BadRequest(
                    sprintf(
                        $this->getLanguage()->translate('unitIsUsedOnEntityAttribute', 'exceptions', 'Unit'),
                        $entity->get('name'),
                        $av['attribute_name'] ?? $av['attribute_id'],
                        $this->getLanguage()->translate($entityName, 'scopeNames'),
                        $record?->get('name') ?? $av['record_id']
                    )
                );
            }
        }

        $caId = $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from($this->getConnection()->quoteIdentifier('classification_attribute'), 't')
            ->where('t.data like :likeLink or t.data like :likeUnit')
            ->andWhere('t.deleted = :false')
            ->setParameter('likeLink', "%\"valueId\":\"{$entity->get('id')}\"%")
            ->setParameter('likeUnit', "%\"valueUnitId\":\"{$entity->get('id')}\"%")
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchOne();

        if (!empty($caId)) {
            $caEntity = $this->getEntityManager()->getRepository('ClassificationAttribute')->get($caId);
            throw new BadRequest(
                sprintf(
                    $this->getLanguage()->translate('unitIsUsedOnClassificationAttribute', 'exceptions', 'Unit'),
                    $entity->get('name'),
                    $caEntity->get('attributeName') ?? $caEntity->get('attributeId'),
                    $caEntity->get('classificationName') ?? $caEntity->get('classificationId')
                )
            );
        }
    }

    public function setUnitAsDefaultForAttributes(Entity $unit): void
    {
        $conn = $this->getDbal();
        foreach ($this->getMetadata()->getSubtypesWithField('Attribute', 'measure') as $subtype) {
            if (!$this->getMetadata()->isSubtypeFieldSupported($subtype, 'defaultUnit')) {
                continue;
            }

            $conn->createQueryBuilder()
                ->update($conn->quoteIdentifier($this->getMapper()->toDb($subtype)))
                ->set('default_unit', ':unitId')
                ->where('measure_id = :measureId')
                ->andWhere('id IN (SELECT a.id FROM ' . $conn->quoteIdentifier('attribute') . ' a WHERE a.deleted = :false)')
                ->setParameter('unitId', $unit->get('id'))
                ->setParameter('measureId', $unit->get('measureId'))
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->executeStatement();
        }
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        foreach ($this->where(['convertToId' => $entity->get('id')])->find() as $unit) {
            $unit->set('convertToId', null);
            $this->getEntityManager()->saveEntity($unit, ['cascadeChange' => true]);
        }
    }

    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options); // TODO: Change the autogenerated stub

        if ($entity->isNew() && $entity->get('measureId') === 'currency') {
            // update currency rates
            $this->container->get(UpdateCurrencyExchangeViaECB::class)->updateCurrencyRates();
        }
    }
}
