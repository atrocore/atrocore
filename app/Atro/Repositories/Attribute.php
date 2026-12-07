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

use Atro\Core\AttributeFieldConverter;
use Atro\Core\EventManager\Event;
use Atro\Core\EventManager\Manager;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\Templates\Repositories\Base;
use Atro\Core\Utils\Database\DBAL\Schema\Converter;
use Atro\Core\Utils\IdGenerator;
use Atro\Core\Utils\RegexUtil;
use Atro\Core\Utils\Util;
use Atro\ORM\DB\RDB\Mapper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Espo\Core\AclManager;
use Espo\ORM\Entity;
use Espo\ORM\IEntity;

class Attribute extends Base
{
    protected function init()
    {
        parent::init();

        $this->addDependency('language');
        $this->addDependency('dataManager');
        $this->addDependency('container');
    }

    public function getAllAttributesIdsForEntity(string $entityName, array $where, array $channels = []): array
    {
        if (!$this->getMetadata()->get("scopes.$entityName.hasAttribute")) {
            return [];
        }

        $tableName = Util::toUnderScore(lcfirst($entityName));

        /* @var $repository Base */
        $repository = $this->getEntityManager()->getRepository($entityName);

        $sp           = $this->getInjection('container')->get('serviceFactory')->create($entityName)->getSelectParams([
            'where' => json_decode(json_encode($where), true),
        ]);
        $sp['select'] = ['id'];

        $qb1 = $repository->getMapper()->createSelectQueryBuilder($repository->get(), $sp, true);

        $qb = $repository->getConnection()->createQueryBuilder()
            ->select('a.id, a.sort_order')
            ->distinct()
            ->from("{$tableName}_attribute_value", 'av')
            ->innerJoin('av', "attribute", 'a', 'av.attribute_id = a.id AND a.deleted=:false')
            ->where("av.{$tableName}_id in ({$qb1->getSQL()})")
            ->orderBy('a.sort_order', 'ASC')
            ->setParameter('false', false, ParameterType::BOOLEAN);

        foreach ($qb1->getParameters() as $parameterName => $value) {
            $qb->setParameter($parameterName, $value, Mapper::getParameterType($value));
        }

        if (class_exists("\\Pim\\Module") && !empty($channels)) {
            $channelSqlParts = [];
            foreach ($channels as $k => $channelId) {
                if ($channelId === 'withoutChannel') {
                    $channelSqlParts[] = "a.channel_id IS NULL";
                } else {
                    $paramName         = "channelId{$k}";
                    $channelSqlParts[] = "a.channel_id = :$paramName";
                    $qb->setParameter($paramName, $channelId);
                }
            }
            $qb->andWhere(implode(' OR ', $channelSqlParts));
        }

        return array_column($qb->fetchAllAssociative(), 'id');
    }

    public function getAttributesByIds(array $attributesIds): array
    {
        $conn = $this->getDbal();

        if (class_exists("\\Pim\\Module")) {
            return $conn->createQueryBuilder()
                ->select('a.*, c.id as channel_id, c.name as channel_name')
                ->from($conn->quoteIdentifier('attribute'), 'a')
                ->where('a.id IN (:ids)')
                ->andWhere('a.deleted=:false')
                ->leftJoin('a', $conn->quoteIdentifier('channel'), 'c', 'a.channel_id=c.id AND c.deleted=:false')
                ->setParameter('ids', $attributesIds, Connection::PARAM_STR_ARRAY)
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        }

        return $conn->createQueryBuilder()
            ->select('*')
            ->from($conn->quoteIdentifier('attribute'))
            ->where('id IN (:ids)')
            ->andWhere('deleted=:false')
            ->setParameter('ids', $attributesIds, Connection::PARAM_STR_ARRAY)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();
    }

    public function getAttributeIdsByIdOrCode(string $entityName, array $values): array
    {
        return $this->getDbal()->createQueryBuilder()
            ->select('id')
            ->from($this->getDbal()->quoteIdentifier("attribute"))
            ->where('id in (:values) or system_name in (:values)')
            ->andWhere('entity_id=:entityName and deleted=:false')
            ->setParameter('values', $values, Connection::PARAM_STR_ARRAY)
            ->setParameter('entityName', $entityName)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();
    }

    public function getCompositeDataForAttributes(array $ids): array
    {
        return $this->getDbal()->createQueryBuilder()
            ->select(['id', 'composite_attribute_id'])
            ->from($this->getDbal()->quoteIdentifier('attribute'))
            ->where('id IN (:ids)')
            ->andWhere('composite_attribute_id IS NOT NULL')
            ->andWhere('deleted = :false')
            ->setParameter('ids', $ids, Connection::PARAM_STR_ARRAY)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();
    }

    public function prepareAllParentsCompositeAttributesIds(string $attributeId, array &$ids = []): void
    {
        $attribute = $this->get($attributeId);
        if (!empty(!empty($attribute->get('compositeAttributeId')))) {
            $ids[] = $attribute->get('compositeAttributeId');
            $this->prepareAllParentsCompositeAttributesIds($attribute->get('compositeAttributeId'), $ids);
        }
    }

    public function prepareAllChildrenCompositeAttributesIds(string $attributeId, array &$ids = []): void
    {
        $children = $this
            ->where([
                'compositeAttributeId' => $attributeId,
                'type'                 => 'composite'
            ])
            ->find();

        foreach ($children as $child) {
            $ids[] = $child->get('id');
            $this->prepareAllChildrenCompositeAttributesIds($child->get('id'), $ids);
        }
    }

    public function prepareAllChildrenAttributesIdsForComposite(string $attributeId, array &$ids = []): void
    {
        $children = $this
            ->where(['compositeAttributeId' => $attributeId])
            ->find();

        foreach ($children as $child) {
            $ids[] = $child->get('id');
            if ($child->get('type') === 'composite') {
                $this->prepareAllChildrenAttributesIdsForComposite($child->get('id'), $ids);
            }
        }
    }

    public function getCompositeAttributeIdsFromClassification(string $classificationId): array
    {
        return $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('a.id')
            ->from('classification_attribute', 'ca')
            ->innerJoin('ca', 'attribute', 'a', 'a.id=ca.attribute_id')
            ->where('ca.classification_id = :classification_id')
            ->setParameter('classification_id', $classificationId)
            ->andWhere('a.type = :type')
            ->setParameter('type', 'composite')
            ->andWhere('a.deleted = :false and ca.deleted = :false')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();
    }

    public function clearCache(): void
    {
        $this->getInjection('dataManager')->setCacheData('attribute_product_fields', null);
    }

    public function inheritAllAttributeValuesFromParents(Entity $entity): void
    {
        $parentsIds = $entity->get('parentsIds') ?? [];
        if (empty($parentsIds)) {
            return;
        }

        $tableName = Util::toUnderScore(lcfirst($entity->getEntityName()));

        // the attributes with the disabled inheritance are linked to the record, but their values are not inherited;
        // a composite attribute has no value, so the setting has no effect on it
        $notInheritedIds = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('id')
            ->from('attribute')
            ->where('disable_inheritance = :true')
            ->andWhere('type != :composite')
            ->andWhere('deleted = :false')
            ->setParameter('true', true, ParameterType::BOOLEAN)
            ->setParameter('composite', 'composite')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();

        foreach ($parentsIds as $parentId) {
            $attrs = $this->getEntityManager()->getConnection()->createQueryBuilder()
                ->select('*')
                ->from("{$tableName}_attribute_value")
                ->where("{$tableName}_id=:id")
                ->setParameter('id', $parentId)
                ->fetchAllAssociative();

            if (empty($attrs)) {
                continue;
            }

            foreach ($attrs as $attr) {
                if (in_array($attr['attribute_id'], $notInheritedIds, true)) {
                    // a value given to the record on its creation is kept
                    if (!$this->hasAttributeValue($entity->getEntityName(), $entity->get('id'), $attr['attribute_id'])) {
                        $this->addEmptyAttributeValue($tableName, $entity->get('id'), $attr['attribute_id']);
                    }
                    continue;
                }

                $this->getEntityManager()->getConnection()->createQueryBuilder()
                    ->delete("{$tableName}_attribute_value")
                    ->where("{$tableName}_id = :recordId")
                    ->andWhere("attribute_id = :attributeId")
                    ->setParameter('recordId', $entity->get('id'))
                    ->setParameter('attributeId', $attr['attribute_id'])
                    ->executeQuery();


                $attr['id']              = IdGenerator::uuid();
                $attr["{$tableName}_id"] = $entity->get('id');

                $qb = $this->getEntityManager()->getConnection()->createQueryBuilder();
                $qb->insert("{$tableName}_attribute_value");
                foreach ($attr as $column => $value) {
                    $qb->setValue($column, ":{$column}");
                    $qb->setParameter($column, $value, Mapper::getParameterType($value));
                }
                $qb->executeQuery();
            }
        }
    }

    public function addAttributeValueForComposite(Entity $entity): void
    {
        if (empty($entity->get('compositeAttributeId'))) {
            return;
        }

        $attributesIds = [$entity->get('compositeAttributeId')];
        $this->prepareAllParentsCompositeAttributesIds($entity->get('compositeAttributeId'), $attributesIds);

        $name = Util::toUnderScore(lcfirst($entity->get('entityId')));

        $avIds = $this->getDbal()->createQueryBuilder()
            ->select("{$name}_id")
            ->distinct()
            ->from("{$name}_attribute_value")
            ->where('attribute_id IN (:attributesIds)')
            ->setParameter('attributesIds', $attributesIds, $this->getConnection()::PARAM_STR_ARRAY)
            ->fetchFirstColumn();

        foreach ($avIds as $avId) {
            try {
                // TODO: Use massupdate on mainEntity
                $this->addAttributeValue($entity->get('entityId'), $avId, $entity->get('id'));
            } catch (\Throwable $e) {
                // ignore
            }
        }
    }

    public function addAttributeValue(string $entityName, string $entityId, string $attributeId): void
    {
        $attribute = $this->get($attributeId);
        if (empty($attribute)) {
            throw new NotFound();
        }

        $checkEntity = $this->getMetadata()->get("scopes.$entityName.primaryEntityId") ?? $entityName;
        if ($attribute->get('entityId') !== $checkEntity) {
            throw new BadRequest($this->exception('attributeNotBelongToEntity'));
        }

        $name = Util::toUnderScore(lcfirst($entityName));

        $qb = $this->getDbal()->createQueryBuilder()
            ->insert("{$name}_attribute_value")
            ->setValue('id', ':id')
            ->setValue('attribute_id', ':attributeId')
            ->setValue("{$name}_id", ':entityId')
            ->setParameter('id', IdGenerator::uuid())
            ->setParameter('attributeId', $attributeId)
            ->setParameter('entityId', $entityId);

        $this->setAttributeValueDefaults($qb, $attribute);

        $qb->executeQuery();


        $note = $this->getEntityManager()->getEntity('Note');
        $note->set([
            'type'       => 'Relate',
            'parentType' => $entityName,
            'parentId'   => $entityId,
            'data'       => [
                'relatedType' => 'Attribute',
                'relatedId'   => $attributeId,
                'link'        => lcfirst($entityName) . "AttributeValues"
            ],
        ]);
        $this->getEntityManager()->saveEntity($note);

        if ($this->shouldLinkAddedAttributeToClassification($entityName)) {
            $this->addAttributeToClassification($this->getEntityManager()->getEntity($entityName, $entityId), $attributeId);
        }

        if ($attribute->get('type') === 'composite') {
            $childrenIds = [];
            $this->prepareAllChildrenAttributesIdsForComposite($attribute->get('id'), $childrenIds);
            foreach ($childrenIds as $childId) {
                try {
                    $this->addAttributeValue($entityName, $entityId, $childId);
                } catch (UniqueConstraintViolationException $e) {
                    // ignore
                }
            }
        }
    }

    protected function addEmptyAttributeValue(string $tableName, string $entityId, string $attributeId): void
    {
        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->insert("{$tableName}_attribute_value")
            ->setValue('id', ':id')
            ->setValue('attribute_id', ':attributeId')
            ->setValue("{$tableName}_id", ':entityId')
            ->setParameter('id', IdGenerator::uuid())
            ->setParameter('attributeId', $attributeId)
            ->setParameter('entityId', $entityId);

        $attribute = $this->get($attributeId);
        if (!empty($attribute)) {
            $this->setAttributeValueDefaults($qb, $attribute);
        }

        $qb->executeQuery();
    }

    protected function setAttributeValueDefaults(QueryBuilder $qb, Entity $attribute): void
    {
        if (!empty($attribute->get('defaultUnit'))) {
            $qb->setValue('reference_value', ':unitId')
                ->setParameter('unitId', $attribute->get('defaultUnit'));
        }

        if ($attribute->get('type') === 'bool' && $attribute->get('notNull')) {
            $qb->setValue('bool_value', ':false')
                ->setParameter('false', false, ParameterType::BOOLEAN);
        }
    }

    public function shouldLinkAddedAttributeToClassification(string $entityName): bool
    {
        return !empty($this->getMetadata()->get(['scopes', $entityName, 'hasClassification'])) &&
            !empty($this->getMetadata()->get(['scopes', $entityName, 'linkAttributesWithClassificationAutomatically']));
    }

    public function addAttributeToClassification(IEntity $entity, string $attributeId): void
    {
        $classifications = $entity->get('classifications');

        if (!empty($classifications) && count($classifications) === 1) {
            $classification = $classifications[0];

            $exists = $this->getEntityManager()->getConnection()->createQueryBuilder()
                ->select('id')
                ->from('classification_attribute')
                ->where('attribute_id=:attributeId')
                ->andWhere('classification_id=:classificationId')
                ->setParameter('attributeId', $attributeId)
                ->setParameter('classificationId', $classification->get('id'))
                ->fetchOne();

            if (empty($exists)) {
                $input                   = new \stdClass();
                $input->classificationId = $classification->get('id');
                $input->attributeId      = $attributeId;
                $this->getInjection('container')->get('serviceFactory')->create('ClassificationAttribute')->createEntity($input);
            }
        }
    }

    public function upsertAttributeValue(IEntity $entity, string $fieldName, $value, bool $insertOnly = false): void
    {
        $name      = Util::toUnderScore(lcfirst($entity->getEntityName()));
        $valColumn = $entity->fields[$fieldName]['column'] ?? null;

        if (empty($valColumn)) {
            return;
        }

        if (is_array($value)) {
            $value = json_encode($value);
        }

        if ($value === null && isset($entity->entityDefs['fields'][$fieldName]['default'])) {
            $value = $entity->entityDefs['fields'][$fieldName]['default'];
        }

        if (!$this->getAcl()->check($entity->getEntityName(), 'createAttributeValue')) {
            if ($insertOnly) {
                return;
            }

            $this->getDbal()->createQueryBuilder()
                ->update("{$name}_attribute_value")
                ->set($valColumn, ":value")
                ->where("{$name}_id=:entityId")
                ->andWhere("attribute_id=:attributeId")
                ->setParameter('value', $value, Mapper::getParameterType($value))
                ->setParameter('entityId', $entity->id)
                ->setParameter('attributeId', $entity->fields[$fieldName]['attributeId'])
                ->executeQuery();
        } else {
            $sql = "INSERT INTO {$name}_attribute_value (id, {$name}_id, attribute_id, $valColumn) VALUES (:id, :entityId, :attributeId, :value)";
            if (!$insertOnly) {
                if (Converter::isPgSQL($this->getDbal())) {
                    $sql .= " ON CONFLICT ({$name}_id, attribute_id) DO UPDATE SET $valColumn = EXCLUDED.$valColumn RETURNING xmax";
                } else {
                    $sql .= " ON DUPLICATE KEY UPDATE $valColumn = VALUES($valColumn)";
                }
            } else {
                if (Converter::isPgSQL($this->getDbal())) {
                    $sql .= ' ON CONFLICT DO NOTHING';
                } else {
                    $sql = str_replace('INSERT INTO', 'INSERT IGNORE INTO', $sql);
                }
            }

            $stmt             = $this->getEntityManager()->getPDO()->prepare($sql);
            $attributeValueId = IdGenerator::uuid();

            $stmt->bindValue(':id', $attributeValueId);
            $stmt->bindValue(':entityId', $entity->id);
            $stmt->bindValue(':attributeId', $entity->fields[$fieldName]['attributeId']);

            if ($entity->fields[$fieldName]['type'] === 'bool') {
                $stmt->bindValue(':value', $value, \PDO::PARAM_BOOL);
            } else {
                $stmt->bindValue(':value', $value);
            }

            try {
                $stmt->execute();

                $attributesDefs = $entity->get('attributesDefs');
                if ($attributesDefs instanceof \stdClass) {
                    $attributesDefs = json_decode(json_encode($attributesDefs), true);
                }
                if (empty($attributesDefs[$fieldName]['attributeValueId'])) {
                    foreach ($attributesDefs as $key => $attributeDef) {
                        if ($attributeDef['attributeId'] === $entity->fields[$fieldName]['attributeId']) {
                            $attributesDefs[$key]['attributeValueId']                     = $attributeValueId;
                            $entity->entityDefs['fields'][$fieldName]['attributeValueId'] = $attributeValueId;
                        }
                    }
                    $entity->set('attributesDefs', $attributesDefs);
                }

                if (Converter::isPgSQL($this->getDbal())) {
                    $result      = $stmt->fetch(\PDO::FETCH_ASSOC);
                    $wasInserted = $result['xmax'] == 0;
                } else {
                    $wasInserted = $stmt->rowCount() === 1;
                }

                if ($wasInserted) {
                    if ($this->shouldLinkAddedAttributeToClassification($entity->getEntityName())) {
                        $this->addAttributeToClassification($entity, $entity->fields[$fieldName]['attributeId']);
                    }

                    $note = $this->getEntityManager()->getEntity('Note');
                    $note->set([
                        'type'       => 'Relate',
                        'parentType' => $entity->getEntityName(),
                        'parentId'   => $entity->id,
                        'data'       => [
                            'relatedType' => 'Attribute',
                            'relatedId'   => $entity->fields[$fieldName]['attributeId'],
                            'link'        => lcfirst($entity->getEntityName()) . "AttributeValues"
                        ],
                    ]);
                    $this->getEntityManager()->saveEntity($note);
                }

            } catch (\PDOException $e) {
                $GLOBALS['log']->error('Upsert attribute error: ' . $e->getMessage());
            }
        }
    }

    /**
     * Writes attribute fields of the entity with one statement per attribute value instead of one per field. All the
     * columns of a value (the value itself, its translations, the unit...) are written together.
     *
     * @param array<string, mixed> $values field name => value
     */
    public function upsertAttributeValues(IEntity $entity, array $values): void
    {
        $entityName = $entity->getEntityName();
        $name       = Util::toUnderScore(lcfirst($entityName));
        $isPgSQL    = Converter::isPgSQL($this->getDbal());
        $canCreate  = $this->getAcl()->check($entityName, 'createAttributeValue');

        /** @var array<string, array<string, array{column: string, value: mixed, isBool: bool}>> $groups attribute id => field name => column */
        $groups = [];
        foreach ($values as $fieldName => $value) {
            $valColumn = $entity->fields[$fieldName]['column'] ?? null;
            if (empty($valColumn)) {
                continue;
            }

            if (is_array($value)) {
                $value = json_encode($value);
            }

            if ($value === null && isset($entity->entityDefs['fields'][$fieldName]['default'])) {
                $value = $entity->entityDefs['fields'][$fieldName]['default'];
            }

            $groups[$entity->fields[$fieldName]['attributeId']][$fieldName] = [
                'column' => $valColumn,
                'value'  => $value,
                'isBool' => $entity->fields[$fieldName]['type'] === 'bool',
            ];
        }

        foreach ($groups as $attributeId => $fields) {
            if (!$canCreate) {
                $qb = $this->getDbal()->createQueryBuilder()->update("{$name}_attribute_value");
                $i  = 0;
                foreach ($fields as $field) {
                    $qb->set($field['column'], ":value$i")->setParameter("value$i", $field['value'], Mapper::getParameterType($field['value']));
                    $i++;
                }
                $qb
                    ->where("{$name}_id=:entityId")
                    ->andWhere("attribute_id=:attributeId")
                    ->setParameter('entityId', $entity->id)
                    ->setParameter('attributeId', $attributeId)
                    ->executeQuery();

                continue;
            }

            $columns   = array_column($fields, 'column');
            $upsertSet = [];
            foreach ($columns as $column) {
                $upsertSet[] = $isPgSQL ? "$column = EXCLUDED.$column" : "$column = VALUES($column)";
            }

            $placeholders = implode(', ', array_map(fn($i) => ":value$i", array_keys($columns)));
            $sql          = "INSERT INTO {$name}_attribute_value (id, {$name}_id, attribute_id, " . implode(', ', $columns) . ") VALUES (:id, :entityId, :attributeId, $placeholders)";
            $sql          .= $isPgSQL
                ? ' ON CONFLICT (' . "{$name}_id, attribute_id" . ') DO UPDATE SET ' . implode(', ', $upsertSet) . ' RETURNING xmax'
                : ' ON DUPLICATE KEY UPDATE ' . implode(', ', $upsertSet);

            $stmt             = $this->getEntityManager()->getPDO()->prepare($sql);
            $attributeValueId = IdGenerator::uuid();

            $stmt->bindValue(':id', $attributeValueId);
            $stmt->bindValue(':entityId', $entity->id);
            $stmt->bindValue(':attributeId', $attributeId);

            foreach (array_values($fields) as $i => $field) {
                if ($field['isBool']) {
                    $stmt->bindValue(":value$i", $field['value'], \PDO::PARAM_BOOL);
                } else {
                    $stmt->bindValue(":value$i", $field['value']);
                }
            }

            try {
                $stmt->execute();

                $attributesDefs = $entity->get('attributesDefs');
                if ($attributesDefs instanceof \stdClass) {
                    $attributesDefs = json_decode(json_encode($attributesDefs), true);
                }

                if (is_array($attributesDefs)) {
                    $isChanged = false;
                    foreach ($fields as $fieldName => $field) {
                        if (!empty($attributesDefs[$fieldName]['attributeValueId'])) {
                            continue;
                        }

                        foreach ($attributesDefs as $key => $attributeDef) {
                            if ($attributeDef['attributeId'] === $attributeId) {
                                $attributesDefs[$key]['attributeValueId']                     = $attributeValueId;
                                $entity->entityDefs['fields'][$fieldName]['attributeValueId'] = $attributeValueId;
                                $isChanged                                                    = true;
                            }
                        }
                    }

                    if ($isChanged) {
                        $entity->set('attributesDefs', $attributesDefs);
                    }
                }

                if ($isPgSQL) {
                    $result      = $stmt->fetch(\PDO::FETCH_ASSOC);
                    $wasInserted = $result['xmax'] == 0;
                } else {
                    $wasInserted = $stmt->rowCount() === 1;
                }

                if ($wasInserted) {
                    if ($this->shouldLinkAddedAttributeToClassification($entityName)) {
                        $this->addAttributeToClassification($entity, $attributeId);
                    }

                    $note = $this->getEntityManager()->getEntity('Note');
                    $note->set([
                        'type'       => 'Relate',
                        'parentType' => $entityName,
                        'parentId'   => $entity->id,
                        'data'       => [
                            'relatedType' => 'Attribute',
                            'relatedId'   => $attributeId,
                            'link'        => lcfirst($entityName) . "AttributeValues"
                        ],
                    ]);
                    $this->getEntityManager()->saveEntity($note);
                }
            } catch (\PDOException $e) {
                $GLOBALS['log']->error('Upsert attribute error: ' . $e->getMessage());
            }
        }
    }

    public function hasAttributeValue(string $entityName, string $entityId, string $attributeId): bool
    {
        $name = Util::toUnderScore(lcfirst($entityName));

        $res = $this->getDbal()->createQueryBuilder()
            ->select('id')
            ->from("{$name}_attribute_value")
            ->where('attribute_id=:attributeId')
            ->andWhere("{$name}_id=:entityId")
            ->setParameter('attributeId', $attributeId)
            ->setParameter('entityId', $entityId)
            ->fetchAssociative();

        return !empty($res);
    }

    public function removeAttributeValue(string $entityName, string $entityId, string $attributeId): bool
    {
        $attribute = $this->get($attributeId);
        if (empty($attribute)) {
            return false;
        }


        if ($attribute->get('type') === 'composite') {
            $childrenIds = [];
            $this->prepareAllChildrenAttributesIdsForComposite($attributeId, $childrenIds);
            foreach ($childrenIds as $childId) {
                $this->removeAttributeValue($entityName, $entityId, $childId);
            }
        }

        $name = Util::toUnderScore(lcfirst($entityName));

        $res = $this->getDbal()->createQueryBuilder()
            ->select('id')
            ->from("{$name}_attribute_value")
            ->where('attribute_id=:attributeId')
            ->andWhere("{$name}_id=:entityId")
            ->setParameter('attributeId', $attributeId)
            ->setParameter('entityId', $entityId)
            ->fetchAssociative();

        if (!empty($res)) {
            $this->getDbal()->createQueryBuilder()
                ->delete("{$name}_attribute_value")
                ->where('attribute_id=:attributeId')
                ->andWhere("{$name}_id=:entityId")
                ->setParameter('attributeId', $attributeId)
                ->setParameter('entityId', $entityId)
                ->executeQuery();

            $note = $this->getEntityManager()->getEntity('Note');
            $note->set([
                'type'       => 'Unrelate',
                'parentType' => $entityName,
                'parentId'   => $entityId,
                'data'       => [
                    'relatedType' => 'Attribute',
                    'relatedId'   => $attributeId,
                    'link'        => lcfirst($entityName) . "AttributeValues"
                ],
            ]);
            $this->getEntityManager()->saveEntity($note);

            $this->getEventManager()->dispatch('AttributeRepository', 'removeAttributeValue',
                new Event(['entityName' => $entityName, 'entityId' => $entityId, 'attributeId' => $attributeId]));
        }

        return true;
    }

    public function updateSortOrder(array $ids, string $field): void
    {
        $column = Util::toUnderScore($field);
        foreach ($ids as $k => $id) {
            $this->getConnection()->createQueryBuilder()
                ->update($this->getConnection()->quoteIdentifier('attribute'), 'a')
                ->set($column, ':sortOrder')
                ->where('a.id = :id')
                ->setParameter('sortOrder', $k * 10)
                ->setParameter('id', $id)
                ->executeQuery();
        }
    }

    public function getMultilingualAttributeTypes(): array
    {
        $attributes = [];
        foreach ($this->getMetadata()->get(['attributes'], []) as $attribute => $attributeDefs) {
            if (!empty($attributeDefs['multilingual'])) {
                $attributes[] = $attribute;
            }
        }

        return $attributes;
    }

    public function beforeSave(Entity $entity, array $options = [])
    {
        if (!$entity->isNew() && $entity->isAttributeChanged('type')) {
            $converterName = $this
                ->getMetadata()
                ->get(['attributes', $entity->getFetched('type'), 'convert', $entity->get('type')]);

            if (empty($converterName)) {
                $message = $this
                    ->getInjection('language')
                    ->translate('noAttributeConverterFound', 'exceptions', 'Attribute');
                throw new BadRequest(sprintf($message, $entity->getFetched('type'), $entity->get('type')));
            }

            $this->getInjection('container')->get($converterName)->convert($entity);
        }

        if ($entity->isNew()) {
            $this->resetNonApplicableTypeFields($entity);
        }

        if (!empty($entity->get('pattern')) && ($entity->isNew() || $entity->isAttributeChanged('pattern'))) {
            if (!RegexUtil::validate($entity->get('pattern'))) {
                throw new BadRequest(
                    sprintf($this->getLanguage()->translate('regexSyntaxError', 'exceptions', 'FieldManager'), 'pattern')
                );
            }
        }

        if (!AttributeFieldConverter::isValidSystemName($entity->get('systemName'))) {
            throw new BadRequest("The System Name must start with a lowercase letter and can contain only letters, numbers, and underscores.");
        }
        if ($this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.fields.{$entity->get('systemName')}")) {
            throw new BadRequest("Field with such System Name exists for the {$entity->get('entityId')}.");
        }

        if (!in_array($entity->get('type'), $this->getMultilingualAttributeTypes())) {
            $entity->set('isMultilang', false);
        }

        if (!$entity->isNew() && $entity->isAttributeChanged('entityId')) {
            throw new BadRequest($this->exception('entityCannotBeChanged'));
        }

        if ($entity->isAttributeChanged('entityId')) {
            if (
                !$this->getMetadata()->get("scopes.{$entity->get('entityId')}.hasAttribute")
                || $this->getMetadata()->get("scopes.{$entity->get('entityId')}.primaryEntityId")
            ) {
                throw new BadRequest($this->exception('entityNotAllowToChoose'));
            }
        }

        if (!$entity->isNew() && in_array($entity->get('type'), ['enum', 'multiEnum']) && $entity->isAttributeChanged('options')) {
            $fetchedData = !empty($entity->getFetched('data')) ? json_decode(json_encode($entity->getFetched('data')), true) : [];

            if (!empty($fetchedData)) {
                $fetchedData = isset($fetchedData['field']) && is_array($fetchedData['field']) ? $fetchedData['field'] : [];
                $fetchedOptions = isset($fetchedData['options']) && is_array($fetchedData['options']) ? $fetchedData['options'] : [];

                $tableName = Util::toUnderScore($entity->get('entityId')) . '_attribute_value';

                $deletedOptions = array_values(array_diff($fetchedOptions, $entity->get('options') ?? []));

                if (!empty($deletedOptions)) {
                    $query = $this
                        ->getDbal()
                        ->createQueryBuilder()
                        ->select('id')
                        ->from($tableName)
                        ->where('attribute_id=:attributeId')
                        ->setParameter('attributeId', $entity->get('id'));

                    $conditions = [$query->expr()->in('varchar_value', ':options')];
                    $query->setParameter('options', $deletedOptions, Mapper::getParameterType($deletedOptions));

                    foreach ($deletedOptions as $i => $option) {
                        $conditions[] = $query->expr()->like('json_value', ":option$i");
                        $query->setParameter("option$i", "%\"$option\"%");
                    }

                    $query->andWhere($query->expr()->or(...$conditions));

                    if (!empty($query->fetchOne())) {
                        throw new BadRequest($this->getLanguage()->translate('listOptionCannotBeDeleted', 'exceptions'));
                    }
                }
            }
        }

        $attributePanel = $this->getEntityManager()->getEntity('AttributePanel', $entity->get('attributePanelId'));
        if (empty($attributePanel)) {
            throw new BadRequest("Attribute panel '{$entity->get('attributePanelId')}' does not exist.");
        }

        if ($entity->get('entityId') !== $attributePanel->get('entityId')) {
            throw new BadRequest($this->exception('wrongAttributeEntity'));
        }

        if (!empty($entity->get('attributeGroupId'))) {
            $attributeGroup = $this->getEntityManager()->getEntity('AttributeGroup', $entity->get('attributeGroupId'));
            if (empty($attributeGroup)) {
                throw new BadRequest("Attribute Group '{$entity->get('attributeGroupId')}' does not exist.");
            }

            if ($entity->get('entityId') !== $attributeGroup->get('entityId')) {
                throw new BadRequest($this->exception('wrongAttributeEntity'));
            }

            if ($entity->get('attributeGroupSortOrder') === null) {
                $entity->set('attributeGroupSortOrder', 0);
            }
        }

        if ($entity->get('sortOrder') === null) {
            $entity->set('sortOrder', 0);
        }

        if (!empty($entity->get('compositeAttributeId'))) {
            if ($entity->get('compositeAttributeId') === $entity->get('id')) {
                throw new BadRequest($this->exception('compositeAttributeCannotBeChild'));
            }

            $composite = $this->get($entity->get('compositeAttributeId'));
            if (empty($composite) || $composite->get('type') !== 'composite') {
                throw new BadRequest($this->exception('compositeAttributeNotFound'));
            }

            if ($composite->get('entityId') !== $entity->get('entityId')) {
                throw new BadRequest($this->exception('attributeEntityMustBeSameAsInCompositeAttribute'));
            }

            while (!empty($composite->get('compositeAttributeId'))) {
                if ($composite->get('id') === $entity->get('id')) {
                    throw new BadRequest($this->exception('compositeAttributeCannotBeChild'));
                }
                $composite = $this->get($composite->get('compositeAttributeId'));
            }
        }

        if ($entity->get('type') === 'composite') {
            $entity->set('fullWidth', true);
        }

        if ($entity->get('type') === 'bool') {
            if ($entity->isNew() || $entity->isAttributeChanged('allowNullForBool')) {
                $entity->set('notNull', empty($entity->get('allowNullForBool')));
            }
        }

        parent::beforeSave($entity, $options);

        $this->validateMinMax($entity);
    }

    protected function resetNonApplicableTypeFields(Entity $entity): void
    {
        $typeRelatedFields = [
            'fileType'                      => ['file'],
            'pattern'                       => ['varchar'],
            'options'                       => ['enum', 'multiEnum'],
            'min'                           => ['int', 'float'],
            'max'                           => ['int', 'float'],
            'maxLength'                     => ['varchar', 'text', 'wysiwyg', 'markdown'],
            'countBytesInsteadOfCharacters' => ['varchar', 'text', 'wysiwyg', 'markdown'],
            'entityType'                    => ['link', 'linkMultiple'],
            'entityField'                   => ['link', 'linkMultiple'],
            'measure'                       => ['int', 'float', 'rangeInt', 'rangeFloat', 'varchar'],
            'prefixEnabled'                 => ['int', 'float', 'varchar'],
            'defaultDate'                   => ['date', 'datetime'],
            'amountOfDigitsAfterComma'      => ['float', 'rangeFloat'],
            'useDisabledTextareaInViewMode' => ['text', 'varchar', 'wysiwyg'],
            'dropdown'                      => ['link', 'linkMultiple'],
            'selectPageSize'                => ['link', 'linkMultiple'],
            'allowNullForBool'              => ['bool'],
            'notNull'                       => ['varchar', 'text', 'markdown', 'wysiwyg', 'url'],
            'trim'                          => ['varchar'],
            'htmlSanitizer'                 => ['wysiwyg'],
            'conditionalDisableOptions'     => ['enum', 'multiEnum', 'link', 'linkMultiple'],
        ];

        foreach ($typeRelatedFields as $field => $types) {
            if (in_array($entity->get('type'), $types)) {
                continue;
            }

            $fieldDefs = $this->getMetadata()->get(['entityDefs', 'Attribute', 'fields', $field], []);
            $default = $fieldDefs['default'] ?? null;

            if (!empty($fieldDefs['virtualField'])) {
                $entity->setVirtualField($field, $default);
            } elseif (in_array($fieldDefs['type'] ?? null, ['link', 'file'])) {
                $entity->set("{$field}Id", null);
                $entity->set("{$field}Name", null);
            } elseif ($entity->hasAttribute($field)) {
                $entity->set($field, $default);
            }
        }
    }

    public function validateMinMax(Entity $entity): void
    {
        if (
            ($entity->isAttributeChanged('max') || $entity->isAttributeChanged('min'))
            && $entity->get('min') !== null
            && $entity->get('max') !== null
            && $entity->get('max') < $entity->get('min')
        ) {
            throw new BadRequest($this->getLanguage()->translate('maxLessThanMin', 'exceptions',
                'Attribute'));
        }
    }


    public function clearAttributeValue(string $scope, string $attributeId, string $column): void
    {
        $table = Util::toUnderScore(lcfirst($scope) . '_attribute_value');
        $conn  = $this->getEntityManager()->getConnection();
        $conn->createQueryBuilder()
            ->update($conn->quoteIdentifier($table))
            ->set($column, ':null')
            ->where('attribute_id = :attributeId')
            ->andWhere("$column is NOT NULL")
            ->setParameter('null', null, ParameterType::NULL)
            ->setParameter('attributeId', $attributeId)
            ->executeQuery();
    }

    public function getEntityAttributes(string $scope): array
    {
        $select = ['id', 'systemName', 'type'];

        if (class_exists('\AdvancedDataManagement\Module')) {
            $select[] = 'output_type';
        }

        return $this->getConnection()->createQueryBuilder()
            ->select(join(',', $select))
            ->from('attribute')
            ->where('entity_id = :entityName and deleted = :false')
            ->setParameter('entityName', $scope)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();
    }

    /**
     * @inheritDoc
     */
    protected function afterSave(Entity $entity, array $options = array())
    {
        parent::afterSave($entity, $options);

        if ($entity->isNew() && !empty($entity->get('compositeAttributeId'))) {
            $this->addAttributeValueForComposite($entity);
        }

        if ($entity->isAttributeChanged('attributePanelId')) {
            $this
                ->getAclManager()
                ->clearAclCache();
        }

        if ($entity->get('type') === 'bool') {
            if (!$entity->isNew() && $entity->isAttributeChanged('notNull') && $entity->get('notNull')) {
                $table = Util::toUnderScore(lcfirst($entity->get('entityId')) . '_attribute_value');
                $this->getDbal()->createQueryBuilder()
                    ->update($table)
                    ->set('bool_value', ':false')
                    ->where('attribute_id = :attributeId')
                    ->andWhere("bool_value is NULL")
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->setParameter('attributeId', $entity->get('id'))
                    ->executeStatement();
            }
        }

        if (in_array($entity->get('type'), ['enum', 'multiEnum']) && $entity->has('translatedOptions')) {
            $this
                ->getTranslationRepository()
                ->setTranslationOptions($entity->get('entityId'), $entity->get('systemName'), (array)$entity->get('translatedOptions'));
        }
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        // Remove attribute from layouts
        $this->removeFromLayout('LayoutListItem', $entity->get('id'));
    }

    protected function removeFromLayout(string $layoutName, string $attributeId): void
    {
        $repository = $this->getEntityManager()->getRepository($layoutName);

        $layoutItem = $repository
            ->where(['attributeId' => $attributeId])
            ->findOne();

        if (!empty($layoutItem)) {
            $repository->remove($layoutItem);
        }
    }

    protected function getAcl()
    {
        return $this->getInjection('container')->get('acl');
    }

    /**
     * @param string $key
     *
     * @return string
     */
    protected function exception(string $key): string
    {
        return $this->getLanguage()->translate($key, "exceptions", "Attribute");
    }

    protected function getEventManager(): Manager
    {
        return $this->getInjection('container')->get('eventManager');
    }

    protected function getAclManager(): AclManager
    {
        return $this->getInjection('container')->get('aclManager');
    }

    protected function getTranslationRepository(): Translation
    {
        return $this->getEntityManager()->getRepository('Translation');
    }
}
