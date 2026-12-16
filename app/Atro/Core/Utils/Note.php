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

namespace Atro\Core\Utils;

use Atro\Core\Container;
use Atro\Entities\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\EntityManager;
use Espo\ORM\Entity as OrmEntity;
use Espo\Services\Stream as StreamService;

class Note
{
    private Container $container;
    private array $streamEnabled = [];
    private array $relationEntityData = [];
    private array $createRelatedData = [];
    private array $auditedFieldsCache = [];
    private ?bool $followCreatedEntities = null;
    private ?StreamService $streamService = null;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    public function afterEntitySaved(OrmEntity $entity): void
    {
        if ($entity->getEntityName() === 'Note') {
            $this->handleAttachments(
                $entity,
                $entity->isNew() ? [] : $this->getAttachmentsIds($entity->getFetched('data')),
                $this->getAttachmentsIds($entity->get('data'))
            );
        }

        if ($entity->isNew()) {
            $this->handleRelationEntity($entity, 'Relate');
        }

        if ($this->streamEnabled($entity->getEntityName())) {
            $this->followEntity($entity);

            if (!$entity->isNew()) {
                $this->handleAudited($entity);
            }
        }

        $this->handleRelation($entity);
    }

    public function afterEntityRemoved(OrmEntity $entity): void
    {
        if ($entity->getEntityName() === 'Note') {
            $this->handleAttachments($entity, $this->getAttachmentsIds($entity->get('data')), []);
        }

        $this->handleRelationEntity($entity, 'Unrelate');

        if ($this->streamEnabled($entity->getEntityName())) {
            $conn = $this->getEntityManager()->getConnection();
            $conn->createQueryBuilder()
                ->update($conn->quoteIdentifier('note'))
                ->set('deleted', ':deleted')
                ->where("parent_type = :entityType")
                ->andWhere("parent_id = :entityId")
                ->setParameter('entityId', $entity->id)
                ->setParameter('entityType', $entity->getEntityName())
                ->setParameter('deleted', true, ParameterType::BOOLEAN)
                ->executeQuery();
        }
    }

    public function afterPersonalDataErased(OrmEntity $entity, array $fields, bool $automatically = false): void
    {
        $this->deleteFieldNotes($entity, $fields);

        if ($this->streamEnabled($entity->getEntityName())) {
            $this->createNote('Erase', $entity->getEntityName(), $entity->id, $automatically ? ['automatically' => true] : []);
        }
    }

    public function streamEnabled(string $entityType): bool
    {
        if (!isset($this->streamEnabled[$entityType])) {
            $this->streamEnabled[$entityType] = empty($this->getMetadata()->get("scopes.{$entityType}.streamDisabled"));
        }

        return $this->streamEnabled[$entityType];
    }

    public function getChangedFieldsData(OrmEntity $entity): array
    {
        $auditedFields = $this->getAuditedFieldsData($entity);

        $updatedFieldList = [];
        $was = [];
        $became = [];

        foreach ($auditedFields as $field => $item) {
            $updated = false;
            foreach ($item['actualList'] as $attribute) {
                if ($entity->hasFetched($attribute) && $entity->isAttributeChanged($attribute)) {
                    $updated = true;
                }
            }
            if ($updated) {
                $updated = false;

                foreach (['actualList', 'notActualList'] as $key) {
                    foreach ($item[$key] as $attribute) {
                        $valueWas = $entity->getFetched($attribute);
                        $valueBecame = $entity->get($attribute);

                        if (!(($valueWas === null || $valueWas === '') && ($valueBecame === null || $valueBecame === ''))) {
                            $was[$attribute] = $valueWas;
                            $became[$attribute] = $valueBecame;
                            $updated = true;
                        }
                    }
                }

                if ($updated) {
                    $updatedFieldList[] = $field;
                }

                if ($item['fieldType'] === 'linkParent') {
                    $wasParentType = $was[$field . 'Type'];
                    $wasParentId = $was[$field . 'Id'];
                    if ($wasParentType && $wasParentId) {
                        if ($this->getEntityManager()->hasRepository($wasParentType)) {
                            $wasParent = $this->getEntityManager()->getEntity($wasParentType, $wasParentId);
                            if ($wasParent) {
                                $was[$field . 'Name'] = $wasParent->get('name');
                            }
                        }
                    }
                }

                if ($item['fieldType'] === 'link') {
                    $fieldDef = $entity->entityDefs['fields'][$field] ?? $this->getMetadata()->get("entityDefs.{$entity->getEntityName()}.fields.$field", []);
                    if (!empty($fieldDef['entityNameField'])) {
                        $entityType = $entity->get($fieldDef['entityNameField']);
                        if ($entityType && $this->getEntityManager()->hasRepository($entityType)) {
                            $wasId = $was[$field . 'Id'] ?? null;
                            if ($wasId) {
                                $wasRecord = $this->getEntityManager()->getEntity($entityType, $wasId);
                                if ($wasRecord) {
                                    $was[$field . 'Name'] = $wasRecord->get('name');
                                }
                            }
                            $becameId = $became[$field . 'Id'] ?? null;
                            if ($becameId) {
                                $becameRecord = $this->getEntityManager()->getEntity($entityType, $becameId);
                                if ($becameRecord) {
                                    $became[$field . 'Name'] = $becameRecord->get('name');
                                }
                            }
                        }
                    } else {
                        $foreignEntity = $entity->entityDefs['fields'][$field]['entity'] ?? $this->getMetadata()->get(['entityDefs', $entity->getEntityName(), 'links', $field, 'entity']);
                        if (!empty($foreignEntity)) {
                            foreach (['was', 'became'] as $k) {
                                $id = ${$k}[$field . 'Id'] ?? null;
                                if ($id) {
                                    ${$k}[$field . 'Name'] = $this->getEntityDisplayName($foreignEntity, $id);
                                }
                            }
                        }
                    }
                }

                $fieldDef = $entity->entityDefs['fields'][$field]
                    ?? $this->getMetadata()->get("entityDefs.{$entity->getEntityName()}.fields.$field", []);

                $foreignEntity = $fieldDef['entity'] ?? null;

                if ($item['fieldType'] === 'linkMultiple' && $foreignEntity !== 'ExtensibleEnumOption') {
                    $foreignEntity = $foreignEntity ?? $this->getMetadata()->get(['entityDefs', $entity->getEntityName(), 'links', $field, 'entity']);
                    if (!empty($foreignEntity)) {
                        foreach (['was', 'became'] as $k) {
                            $ids = ${$k}[$field . 'Ids'] ?? null;
                            if (!empty($ids) && is_array($ids)) {
                                $names = [];
                                foreach ($ids as $id) {
                                    $name = $this->getEntityDisplayName($foreignEntity, $id);
                                    if ($name !== null) {
                                        $names[$id] = $name;
                                    }
                                }
                                if (!empty($names)) {
                                    ${$k}[$field . 'Names'] = $names;
                                }
                            }
                        }
                    }
                }
            }
        }

        $entityType = $entity->getEntityName();
        $fields = $entity->entityDefs['fields'] ?? $this->getMetadata()->get("entityDefs.{$entityType}.fields", []);

        $attributeData = [];
        foreach ($updatedFieldList as $field) {
            $fieldDef = $fields[$field] ?? [];
            if (!empty($fieldDef['attributeId'])) {
                $attributeData[$field] = [
                    'attributeId'   => $fieldDef['attributeId'],
                    'attributeName' => $fieldDef['label'] ?? $field,
                    'fieldType'     => $fieldDef['type'] ?? 'varchar',
                ];
            }
        }

        $result = [
            'fields'     => $updatedFieldList,
            'attributes' => [
                'was'    => $was,
                'became' => $became
            ]
        ];

        if (!empty($attributeData)) {
            $result['attributeData'] = $attributeData;
        }

        if (!empty($entity->subtypeName)) {
            $result['subtype'] = $entity->subtypeName;
        }

        if (!empty($updatedFieldList)) {
            $result['fieldDefs'] = $this->getFieldDefsSnapshot($entity, $updatedFieldList);
        }

        return $result;
    }

    protected function getFieldDefsSnapshot(OrmEntity $entity, array $fieldList): array
    {
        $language = $this->getContainer()->get('defaultLanguage');
        $scope    = $entity->subtypeName ?? $entity->getEntityName();

        $result = [];
        foreach ($fieldList as $field) {
            $fieldDefs = $entity->entityDefs['fields'][$field]
                ?? $this->getMetadata()->get(['entityDefs', $entity->getEntityName(), 'fields', $field], []);

            if (empty($fieldDefs['type'])) {
                continue;
            }

            $snapshot = ['type' => $fieldDefs['type']];
            foreach (['view', 'entity', 'options', 'optionColors', 'measureId', 'isMultilang'] as $param) {
                if (isset($fieldDefs[$param])) {
                    $snapshot[$param] = $fieldDefs[$param];
                }
            }

            $snapshot['label'] = $fieldDefs['label'] ?? $language->translate($field, 'fields', $scope);

            if (!empty($fieldDefs['options']) && is_array($fieldDefs['options'])) {
                $snapshot['translatedOptions'] = [];
                foreach ($fieldDefs['options'] as $option) {
                    $snapshot['translatedOptions'][$option] = $language->translateOption((string)$option, $field, $scope);
                }
            }

            $result[$field] = $snapshot;
        }

        return $result;
    }

    protected function deleteFieldNotes(OrmEntity $entity, array $fields): void
    {
        if (empty($fields)) {
            return;
        }

        $entityType = $entity->getEntityName();

        $foreignLinks = [];
        foreach ($fields as $field) {
            $foreignLink = $this->getMetadata()->get(['entityDefs', $entityType, 'links', $field, 'foreign']);
            if (!empty($foreignLink)) {
                $foreignLinks[] = $foreignLink;
            }
        }

        $conn = $this->getEntityManager()->getDbal();

        $notes = $conn->createQueryBuilder()
            ->select('id, type, parent_type, parent_id, data')
            ->from($conn->quoteIdentifier('note'))
            ->where('type IN (:types)')
            ->andWhere('(parent_type = :entityType AND parent_id = :entityId) OR data LIKE :entityIdLike')
            ->setParameter('types', ['Update', 'Relate', 'Unrelate'], Connection::PARAM_STR_ARRAY)
            ->setParameter('entityType', $entityType)
            ->setParameter('entityId', $entity->id)
            ->setParameter('entityIdLike', '%"' . $entity->id . '"%')
            ->fetchAllAssociative();

        $ids = [];
        foreach ($notes as $note) {
            $data = @json_decode((string)$note['data'], true) ?? [];
            $isOwnNote = $note['parent_type'] === $entityType && $note['parent_id'] === $entity->id;

            if ($note['type'] === 'Update') {
                $isRecordChanges = !empty($data['entityId'])
                    ? ($data['entityType'] ?? null) === $entityType && $data['entityId'] === $entity->id
                    : $isOwnNote;

                if ($isRecordChanges && !empty(array_intersect($data['fields'] ?? [], $fields))) {
                    $ids[] = $note['id'];
                }
                continue;
            }

            $link = $data['link'] ?? null;
            if ($isOwnNote && in_array($link, $fields)) {
                $ids[] = $note['id'];
                continue;
            }

            if (($data['relatedType'] ?? null) === $entityType && ($data['relatedId'] ?? null) === $entity->id && in_array($link, $foreignLinks)) {
                $ids[] = $note['id'];
            }
        }

        foreach (array_chunk($ids, 1000) as $chunk) {
            $conn->createQueryBuilder()
                ->delete($conn->quoteIdentifier('note'))
                ->where('id IN (:ids)')
                ->setParameter('ids', $chunk, Connection::PARAM_STR_ARRAY)
                ->executeQuery();
        }
    }

    protected function followEntity(OrmEntity $entity): void
    {
        $userIdList = [];

        if ($entity->isNew()) {
            if ($this->isFollowCreatedEntities() && $entity->get('createdById') && $entity->get('createdById') === $this->getUser()->id) {
                $this->getStreamService()->followEntity($entity, $entity->get('createdById'));
                $userIdList[] = $entity->get('createdById');
            }
        }

        if (!empty($entity->get('assignedUserId')) && !in_array($entity->get('assignedUserId'), $userIdList) && $entity->isAttributeChanged('assignedUserId')) {
            $user = $this->getEntityManager()->getEntity('User', $entity->get('assignedUserId'));
            if (!empty($user) && !empty($user->get('followEntityOnAssignment'))) {
                $this->getStreamService()->followEntity($entity, $entity->get('assignedUserId'));
                $userIdList[] = $entity->get('assignedUserId');
            }
        }

        if (in_array($this->getUser()->id, $userIdList)) {
            $entity->set('isFollowed', true);
        }
    }

    protected function getAuditedFieldsData(OrmEntity $entity): array
    {
        $entityType = $entity->getEntityName();

        $cacheKey = $entityType . (empty($entity->subtypeName) ? '' : '|' . $entity->subtypeName);

        if (!array_key_exists($cacheKey, $this->auditedFieldsCache)) {
            $auditableTypes = [];
            foreach ($this->getMetadata()->get('fields') as $type => $typeData) {
                if (!empty($typeData['auditable'])) {
                    $auditableTypes[] = $type;
                }
            }

            $systemFields = ['id', 'deleted', 'createdAt', 'modifiedAt', 'createdBy'];

            $fields = $entity->entityDefs['fields'] ?? $this->getMetadata()->get("entityDefs.{$entityType}.fields", []);

            $auditedFields = [];
            foreach ($fields as $field => $d) {

                if (!empty($d['auditableDisabled'])) {
                    continue;
                }

                if (!empty($d['type']) && (in_array($d['type'], $auditableTypes) || ($d['type'] === 'linkMultiple' && !empty($d['attributeId'])))
                    && !in_array($field, $systemFields) && empty($d['notStorable'])) {
                    $auditedFields[$field]['actualList'] = $this->getFieldManager()->getActualAttributeList($entityType, $field, $entity);
                    $auditedFields[$field]['notActualList'] = $this->getFieldManager()->getNotActualAttributeList($entityType, $field, $entity);
                    $auditedFields[$field]['fieldType'] = $d['type'];
                }
            }

            $this->auditedFieldsCache[$cacheKey] = $auditedFields;
        }

        return $this->auditedFieldsCache[$cacheKey];
    }

    protected function handleAudited(OrmEntity $entity): void
    {
        $data = $this->getChangedFieldsData($entity);

        if (!empty($data['fields']) && !empty($data['attributes']['was']) && !empty($data['attributes']['became'])) {
            $this->createNote('Update', $entity->getEntityName(), $entity->id, $data);

            $this->setRelationEntityData($entity);
            if (!empty($this->relationEntityData[$entity->getEntityName() . '_LinksToRecord'])) {
                $nameField = $this->getNameField($entity->getEntityName());
                foreach ($this->relationEntityData[$entity->getEntityName() . '_LinksToRecord'] as $link => $entityType) {
                    if (!empty($entity->get($link . 'Id'))) {
                        $this->createNote('Update', $entityType,
                            $entity->get($link . 'Id'), array_merge($data, [
                                    'entityId'    => $entity->id,
                                    'entityType'  => $entity->getEntityName(),
                                    'relatedId'   => $entity->id,
                                    'relatedType' => $entity->getEntityName(),
                                    'relatedName' => $nameField !== null ? $entity->get($nameField) : null,
                                ]
                            ));
                    }
                }
            }

            if (empty($this->relationEntityData[$entity->getEntityName()])) {
                return;
            }

            if (is_null($entity->get($this->relationEntityData[$entity->getEntityName()]['field1']))) {
                return;
            }

            $relatedId1 = $entity->get($this->relationEntityData[$entity->getEntityName()]['field2']);
            $relatedType1 = $this->relationEntityData[$entity->getEntityName()]['entity2'];
            $relatedName1 = $this->getEntityDisplayName($relatedType1, $relatedId1);
            $this->createNote('Update', $this->relationEntityData[$entity->getEntityName()]['entity1'],
                $entity->get($this->relationEntityData[$entity->getEntityName()]['field1']), array_merge($data, [
                        'entityId'    => $entity->id,
                        'entityType'  => $entity->getEntityName(),
                        'relatedId'   => $relatedId1,
                        'relatedType' => $relatedType1,
                        'relatedName' => $relatedName1,
                    ]
                ));

            if (!is_null($entity->get($this->relationEntityData[$entity->getEntityName()]['field2']))) {
                $relatedId2 = $entity->get($this->relationEntityData[$entity->getEntityName()]['field1']);
                $relatedType2 = $this->relationEntityData[$entity->getEntityName()]['entity1'];
                $relatedName2 = $this->getEntityDisplayName($relatedType2, $relatedId2);
                $this->createNote('Update', $this->relationEntityData[$entity->getEntityName()]['entity2'],
                    $entity->get($this->relationEntityData[$entity->getEntityName()]['field2']), array_merge($data, [
                            'entityId'    => $entity->id,
                            'entityType'  => $entity->getEntityName(),
                            'relatedId'   => $relatedId2,
                            'relatedType' => $relatedType2,
                            'relatedName' => $relatedName2,
                        ]
                    ));
            }
        }
    }

    protected function handleRelation(OrmEntity $entity): void
    {
        if (!$this->streamEnabled($entity->getEntityName())) {
            return;
        }

        if (!isset($this->createRelatedData[$entity->getEntityName()])) {
            $this->createRelatedData[$entity->getEntityName()] = [];

            foreach ($this->getMetadata()->get(['entityDefs', $entity->getEntityName(), 'fields'], []) as $field => $defs) {
                if (!empty($defs['type']) && $defs['type'] === 'file') {
                    $this->createRelatedData[$entity->getEntityName()][$field . 'Id'] = ['File', null];
                }
            }

            foreach ($this->getMetadata()->get(['entityDefs', $entity->getEntityName(), 'links'], []) as $link => $defs) {
                if (!empty($defs['type']) && $defs['type'] === 'belongsTo' && !empty($defs['entity']) && $this->streamEnabled($defs['entity'])) {
                    if ($entity->isNew() && $this->getMetadata()->get(['scopes', $entity->getEntityName(), 'type']) === 'Relation' &&
                        !empty($this->getMetadata()->get(['entityDefs', $entity->getEntityName(), 'fields', $link, 'relationField']))
                    ) {
                        continue;
                    }

                    if (!empty($defs['foreign']) && $this->getMetadata()->get(['entityDefs', $defs['entity'], 'fields', $defs['foreign'], 'auditableDisabled'])) {
                        continue;
                    }

                    $this->createRelatedData[$entity->getEntityName()][$link . 'Id'] = [$defs['entity'], $defs['foreign'] ?? null];
                }
            }
        }

        $relatedData = $this->createRelatedData[$entity->getEntityName()];
        foreach ($entity->entityDefs['fields'] ?? [] as $field => $defs) {
            if (!empty($defs['attributeId']) && ($defs['type'] ?? null) === 'file') {
                $relatedData[$field . 'Id'] = ['File', null];
            }
        }

        foreach ($relatedData as $field => list($scope, $foreignLink)) {
            if (!$this->isRelationAudited($scope, $foreignLink)) {
                continue;
            }
            if ($entity->isAttributeChanged($field)) {
                $wasValue = $entity->getFetched($field);
                $value = $entity->get($field);
                $nameField = $this->getNameField($entity->getEntityName());
                $entityDisplayName = $nameField !== null ? $entity->get($nameField) : null;
                if (!empty($value)) {
                    $this->createNote('Relate', $scope, $value, [
                        'relatedType' => $entity->getEntityName(),
                        'relatedId'   => $entity->id,
                        'relatedName' => $entityDisplayName,
                        'link'        => $foreignLink
                    ]);
                    if (!empty($wasValue)) {
                        $this->createNote('Unrelate', $scope, $wasValue, [
                            'relatedType' => $entity->getEntityName(),
                            'relatedId'   => $entity->id,
                            'relatedName' => $entityDisplayName,
                            'link'        => $foreignLink
                        ]);
                    }
                } elseif (!empty($wasValue)) {
                    $this->createNote('Unrelate', $scope, $wasValue, [
                        'relatedType' => $entity->getEntityName(),
                        'relatedId'   => $entity->id,
                        'relatedName' => $entityDisplayName,
                        'link'        => $foreignLink
                    ]);
                }
            }
        }
    }

    protected function handleAttachments(OrmEntity $note, array $wasIds, array $becameIds): void
    {
        $parentType = $note->get('parentType');
        $parentId = $note->get('parentId');

        if (empty($parentType) || empty($parentId) || !$this->streamEnabled($parentType) || !$this->isRelationAudited('File', null)) {
            return;
        }

        $added = array_diff($becameIds, $wasIds);
        $removed = array_diff($wasIds, $becameIds);
        if (empty($added) && empty($removed)) {
            return;
        }

        $data = [
            'relatedType' => $parentType,
            'relatedId'   => $parentId,
            'relatedName' => $this->getEntityDisplayName($parentType, $parentId),
            'link'        => null,
        ];

        foreach ($added as $fileId) {
            $this->createNote('Relate', 'File', $fileId, $data);
        }

        foreach ($removed as $fileId) {
            $this->createNote('Unrelate', 'File', $fileId, $data);
        }
    }

    protected function getAttachmentsIds($data): array
    {
        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        $ids = ((array)($data ?? []))['attachmentsIds'] ?? [];

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    protected function isRelationAudited(string $scope, ?string $foreignLink): bool
    {
        if ($foreignLink === null) {
            return $this->streamEnabled($scope) && !empty($this->getMetadata()->get(['scopes', $scope, 'defaultRelationAudited']));
        }

        return !empty($this->getMetadata()->get(['entityDefs', $scope, 'fields', $foreignLink, 'isAuditableRelation']));
    }

    protected function createNote(string $type, string $parentType, string $parentId, array $data): void
    {
        if (!isset($data['parentName'])) {
            $data['parentName'] = $this->getEntityDisplayName($parentType, $parentId);
        }

        $note = $this->getEntityManager()->getEntity('Note');
        $note->set([
            'type'       => $type,
            'parentType' => $parentType,
            'parentId'   => $parentId,
            'data'       => $data,
        ]);
        $this->getEntityManager()->saveEntity($note);
    }

    protected function setRelationEntityData($entity)
    {
        if (!isset($this->relationEntityData[$entity->getEntityName()])) {
            $this->relationEntityData[$entity->getEntityName()] = [];
            if ($this->getMetadata()->get(['scopes', $entity->getEntityName(), 'type']) === 'Relation') {
                $relationFields = $this->getEntityManager()->getRepository($entity->getEntityName())->getRelationFields();
                if (isset($relationFields[1]) && isset($relationFields[0])) {
                    $this->relationEntityData[$entity->getEntityName()]['field1'] = $relationFields[0] . 'Id';
                    $this->relationEntityData[$entity->getEntityName()]['entity1'] = $this->getMetadata()
                        ->get(['entityDefs', $entity->getEntityName(), 'links', $relationFields[0], 'entity']);
                    foreach ($this->getMetadata()->get(['entityDefs', $this->relationEntityData[$entity->getEntityName()]['entity1'], 'links'], []) as $link => $defs) {
                        if (!empty($defs['relationName']) && ucfirst($defs['relationName']) === $entity->getEntityName()) {
                            if (isset($defs['midKeys'])) {
                                if ($defs['midKeys'][0] !== $this->relationEntityData[$entity->getEntityName()]['field1']) {
                                    continue;
                                }
                            }
                            $this->relationEntityData[$entity->getEntityName()]['link1'] = $link;
                            break;
                        }
                    }

                    $this->relationEntityData[$entity->getEntityName()]['field2'] = $relationFields[1] . 'Id';
                    $this->relationEntityData[$entity->getEntityName()]['entity2'] = $this->getMetadata()
                        ->get(['entityDefs', $entity->getEntityName(), 'links', $relationFields[1], 'entity']);
                    foreach ($this->getMetadata()->get(['entityDefs', $this->relationEntityData[$entity->getEntityName()]['entity2'], 'links'], []) as $link => $defs) {
                        if (!empty($defs['relationName']) && ucfirst($defs['relationName']) === $entity->getEntityName()) {
                            if (isset($defs['midKeys'])) {
                                if ($defs['midKeys'][0] !== $this->relationEntityData[$entity->getEntityName()]['field2']) {
                                    continue;
                                }
                            }
                            $this->relationEntityData[$entity->getEntityName()]['link2'] = $link;
                            break;
                        }
                    }
                }
            }
        }

        $key = $entity->getEntityName() . '_LinksToRecord';
        if (!isset($this->relationEntityData[$key])) {
            $this->relationEntityData[$key] = [];
            foreach ($this->getMetadata()->get(['entityDefs', $entity->getEntityName(), 'links'], []) as $link => $defs) {
                if (!empty($defs['type']) && $defs['type'] === 'belongsTo' && !empty($defs['foreign']) && !empty($this->getMetadata()->get(['entityDefs', $defs['entity'], 'fields', $defs['foreign'], 'recordRelatedChangesInStream']))) {
                    $this->relationEntityData[$key][$link] = $defs['entity'];
                }
            }
        }
    }

    protected function handleRelationEntity(OrmEntity $entity, string $type): void
    {
        $this->setRelationEntityData($entity);
        if (empty($this->relationEntityData[$entity->getEntityName()])) {
            return;
        }

        $defaultRelationScopeAudited = [];
        foreach ($this->getMetadata()->get(['scopes']) as $scopeKey => $scopeDefs) {
            if (!empty($scopeDefs['defaultRelationAudited'])) {
                $defaultRelationScopeAudited[] = $scopeKey;
            }
        }

        $fieldDefs = $this->getMetadata()->get([
            'entityDefs',
            $this->relationEntityData[$entity->getEntityName()]['entity1'],
            'fields',
            $this->relationEntityData[$entity->getEntityName()]['link1'],
        ]);
        if (
            $this->streamEnabled($this->relationEntityData[$entity->getEntityName()]['entity1'])
            && (!empty($fieldDefs['isAuditableRelation'])
                || (!isset($fieldDefs['isAuditableRelation']) && in_array($this->relationEntityData[$entity->getEntityName()]['entity2'], $defaultRelationScopeAudited)))
            && !is_null($entity->get($this->relationEntityData[$entity->getEntityName()]['field1']))
        ) {
            $relatedId = $entity->get($this->relationEntityData[$entity->getEntityName()]['field2']);
            $relatedType = $this->relationEntityData[$entity->getEntityName()]['entity2'];
            $relatedName = $this->getEntityDisplayName($relatedType, $relatedId);
            $this->createNote($type, $this->relationEntityData[$entity->getEntityName()]['entity1'], $entity->get($this->relationEntityData[$entity->getEntityName()]['field1']), [
                'entityId'    => $entity->id,
                'entityType'  => $entity->getEntityName(),
                'relatedId'   => $relatedId,
                'relatedType' => $relatedType,
                'relatedName' => $relatedName,
                'link'        => $this->relationEntityData[$entity->getEntityName()]['link1']
            ]);
        }

        $fieldDefs = $this->getMetadata()->get([
            'entityDefs',
            $this->relationEntityData[$entity->getEntityName()]['entity2'],
            'fields',
            $this->relationEntityData[$entity->getEntityName()]['link2'],
        ]);

        if (
            $this->streamEnabled($this->relationEntityData[$entity->getEntityName()]['entity2'])
            && (!empty($fieldDefs['isAuditableRelation'])
                || (!isset($fieldDefs['isAuditableRelation']) && in_array($this->relationEntityData[$entity->getEntityName()]['entity1'], $defaultRelationScopeAudited)))
            && !is_null($entity->get($this->relationEntityData[$entity->getEntityName()]['field2']))
        ) {
            $relatedId = $entity->get($this->relationEntityData[$entity->getEntityName()]['field1']);
            $relatedType = $this->relationEntityData[$entity->getEntityName()]['entity1'];
            $relatedName = $this->getEntityDisplayName($relatedType, $relatedId);
            $this->createNote($type, $this->relationEntityData[$entity->getEntityName()]['entity2'], $entity->get($this->relationEntityData[$entity->getEntityName()]['field2']), [
                'entityId'    => $entity->id,
                'entityType'  => $entity->getEntityName(),
                'relatedId'   => $relatedId,
                'relatedType' => $relatedType,
                'relatedName' => $relatedName,
                'link'        => $this->relationEntityData[$entity->getEntityName()]['link2']
            ]);
        }

    }

    protected function isFollowCreatedEntities(): bool
    {
        if ($this->followCreatedEntities === null) {
            if ($this->getUser()->isSystemUser()) {
                $this->followCreatedEntities = false;
            } else {
                $this->followCreatedEntities = !empty($this->getUser()->get('followCreatedEntities'));
            }
        }

        return $this->followCreatedEntities;
    }

    protected function getStreamService(): StreamService
    {
        if ($this->streamService === null) {
            $this->streamService = $this->getContainer()->get('serviceFactory')->create('Stream');
        }

        return $this->streamService;
    }

    protected function getFieldManager(): FieldManager
    {
        return $this->getContainer()->get('fieldManager');
    }

    private function getNameField(string $entityType): ?string
    {
        $nameField = $this->getMetadata()->get(['scopes', $entityType, 'nameField']) ?? 'name';
        $fieldDefs = $this->getMetadata()->get(['entityDefs', $entityType, 'fields', $nameField]);
        if (empty($fieldDefs)) {
            return null;
        }
        return $nameField;
    }

    private function getEntityDisplayName(string $entityType, ?string $entityId): ?string
    {
        if ($entityId === null || $entityId === '') {
            return null;
        }
        try {
            $nameField = $this->getNameField($entityType);
            if ($nameField === null) {
                return null;
            }
            $entity = $this->getEntityManager()->getRepository($entityType)
                ->select(['id', $nameField])
                ->where(['id' => $entityId])
                ->findOne();
            if ($entity) {
                return $entity->get($nameField);
            }
        } catch (\Throwable $e) {
        }
        return null;
    }

    private function getContainer(): Container
    {
        return $this->container;
    }

    private function getUser(): User
    {
        return $this->getContainer()->get('user');
    }

    private function getEntityManager(): EntityManager
    {
        return $this->getContainer()->get('entityManager');
    }

    private function getMetadata(): Metadata
    {
        return $this->getContainer()->get('metadata');
    }
}
