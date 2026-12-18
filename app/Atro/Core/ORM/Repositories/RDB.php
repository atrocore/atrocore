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

namespace Atro\Core\ORM\Repositories;

use Atro\Core\ErasureResolver\AbstractErasureResolver;
use Atro\DTOs\Erasure\ErasureDataDTO;
use Atro\DTOs\Erasure\ErasureFieldDataDTO;
use Atro\Core\AttributeFieldConverter;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Error;
use Atro\Core\Exceptions\NotUnique;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\EventManager\Event;
use Atro\Core\PendingEntityActionManager;
use Atro\Core\UserContext;
use Atro\Core\Utils\IdGenerator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\Language;
use Atro\Core\Utils\Metadata;
use Atro\Core\Utils\Util;
use Espo\ORM\Entity;

class RDB extends \Espo\ORM\Repositories\RDB
{
    protected $processFieldsAfterSaveDisabled = false;
    protected $processFieldsBeforeSaveDisabled = false;
    protected $processFieldsAfterRemoveDisabled = false;

    protected function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }

    protected function getConfig(): Config
    {
        return $this->container->get('config');
    }

    protected function getFieldManagerUtil()
    {
        return $this->container->get('fieldManagerUtil');
    }

    protected function beforeRemove(Entity $entity, array $options = [])
    {
        parent::beforeRemove($entity, $options);

        $this->dispatch('beforeRemove', $entity, $options);

        $nowString = date('Y-m-d H:i:s');
        if ($entity->hasAttribute('modifiedAt')) {
            $entity->set('modifiedAt', $nowString);
        }
        if ($entity->hasAttribute('modifiedById')) {
            $user         = $this->getEntityManager()->getUser();
            $modifiedById = empty($user) ? $this->getConfig()->get('systemUserId') : $user->id;
            $entity->set('modifiedById', $modifiedById);
        }
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        if ($entity->shouldApplyUpdatedFields()) {
            foreach ($this->getModifiedExtendedLinks() as $link => $onRelatedChange) {
                $this->updateModifiedAtOfRelated($entity, $link);
            }
        }

        $this->dispatch('afterRemove', $entity, $options);
    }

    public function deleteFromDb(string $id): bool
    {
        $deleteRelEntities = !empty($this->getMemoryStorage()->get('deleteRelEntities'));

        if (!$deleteRelEntities) {
            /** @var Entity $entity */
            $entity = $this->getMapper()->selectById($this->getEntityFactory()->create($this->entityType), $id, ['withDeleted' => true]);
        }

        $res = parent::deleteFromDb($id);

        // remove all many-many relation entities
        if (!$deleteRelEntities && !empty($entity)) {
            $this->getMemoryStorage()->set('deleteRelEntities', true);
            foreach ($entity->getRelations() as $defs) {
                if (!empty($defs['relationName']) && !empty($defs['key']) && !empty($defs['midKeys'][0])) {
                    $this->deleteRelationEntities(ucfirst($defs['relationName']), $defs['midKeys'][0], $entity->get($defs['key']));
                }
            }

            foreach ($this->getRelationEntitiesWithoutForeignLink() as $relationEntity) {
                $this->deleteRelationEntities($relationEntity, lcfirst($this->entityType) . 'Id', $entity->get('id'));
            }
        }

        return $res;
    }

    protected function deleteRelationEntities(string $relationEntity, string $key, $value): void
    {
        $repository = $this->getEntityManager()->getRepository($relationEntity);
        while (true) {
            $collection = $repository
                ->select(['id'])
                ->where([$key => $value])
                ->limit(0, $this->getConfig()->get('removeCollectionPart', 2000))
                ->find();
            if (empty($collection[0])) {
                break;
            }
            foreach ($collection as $item) {
                $repository->deleteFromDb($item->get('id'));
            }
        }
    }

    protected function getRelationEntitiesWithoutForeignLink(): array
    {
        $result = [];
        foreach ($this->getMetadata()->get('entityDefs', []) as $entityName => $entityDefs) {
            foreach ($entityDefs['links'] ?? [] as $defs) {
                if (
                    ($defs['type'] ?? null) === 'hasMany'
                    && ($defs['entity'] ?? null) === $this->entityType
                    && !empty($defs['relationName'])
                    && empty($defs['foreign'])
                    && $this->getMetadata()->get(['scopes', ucfirst($defs['relationName']), 'type']) === 'Relation'
                ) {
                    $result[] = ucfirst($defs['relationName']);
                }
            }
        }

        return array_unique($result);
    }

    protected function beforeMassRelate(Entity $entity, $relationName, array $params = [], array $options = [])
    {
        parent::beforeMassRelate($entity, $relationName, $params, $options);

        $this->dispatch('beforeMassRelate', $entity, $options, $relationName, $params);
    }

    protected function afterMassRelate(Entity $entity, $relationName, array $params = [], array $options = [])
    {
        parent::afterMassRelate($entity, $relationName, $params, $options);

        $this->dispatch('afterMassRelate', $entity, $options, $relationName, $params);
    }

    public function markedAsDeleted(string $id): bool
    {
        $res = $this->getConnection()->createQueryBuilder()
            ->select('id')
            ->from($this->getConnection()->quoteIdentifier($this->getMapper()->toDb($this->entityType)))
            ->where('id=:id')
            ->setParameter('id', $id)
            ->fetchAssociative();

        return !empty($res);
    }

    public function restore(string $id)
    {
        $this->beforeRestore($id);

        $result = $this->getConnection()
            ->createQueryBuilder()
            ->update($this->getConnection()->quoteIdentifier(Util::toUnderScore(lcfirst($this->entityType))))
            ->set('deleted', ':false')
            ->where('id=:id')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('id', $id)
            ->executeQuery();

        if ($result) {
            $entity = $this->get($id);
            $this->afterRestore($entity);
        }

        return $entity ?? false;
    }

    protected function beforeRelate(Entity $entity, $relationName, $foreign, $data = null, array $options = [])
    {
        parent::beforeRelate($entity, $relationName, $foreign, $data, $options);

        // dispatch an event
        $this->dispatch('beforeRelate', $entity, $options, $relationName, $data, $foreign);
    }

    protected function afterRelate(Entity $entity, $relationName, $foreign, $data = null, array $options = [])
    {
        parent::afterRelate($entity, $relationName, $foreign, $data, $options);

        // dispatch an event
        $this->dispatch('afterRelate', $entity, $options, $relationName, $data, $foreign);
    }

    protected function beforeUnrelate(Entity $entity, $relationName, $foreign, array $options = [])
    {
        parent::beforeUnrelate($entity, $relationName, $foreign, $options);

        // dispatch an event
        $this->dispatch('beforeUnrelate', $entity, $options, $relationName, null, $foreign);
    }

    protected function afterUnrelate(Entity $entity, $relationName, $foreign, array $options = [])
    {
        parent::afterUnrelate($entity, $relationName, $foreign, $options);

        // dispatch an event
        $this->dispatch('afterUnrelate', $entity, $options, $relationName, null, $foreign);
    }

    protected function validateFieldsByType(Entity $entity): void
    {
        foreach ($entity->entityDefs['fields'] ?? $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'fields'], []) as $fieldName => $fieldData) {
            if (isset($fieldData['type'])) {
                $method = "validate" . ucfirst($fieldData['type']);
                if (method_exists($this, $method)) {
                    $this->$method($entity, $fieldName, $fieldData);
                }
            }
        }
    }

    protected function prepareFieldsByType(Entity $entity): void
    {
        foreach ($entity->entityDefs['fields'] ?? $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'fields'], []) as $fieldName => $fieldData) {
            if (isset($fieldData['type'])) {
                $method = "prepareFieldType" . ucfirst($fieldData['type']);
                if (method_exists($this, $method)) {
                    $this->$method($entity, $fieldName, $fieldData);
                }
            }
        }
    }

    protected function validateEmail(Entity $entity, string $fieldName, array $fieldData): void
    {
        if ($entity->isAttributeChanged($fieldName) && !empty($entity->get($fieldName))) {
            if (!filter_var($entity->get($fieldName), FILTER_VALIDATE_EMAIL)) {
                throw new BadRequest(
                    sprintf($this->getLanguage()->translate('emailIsInvalid', 'exceptions'), $this->getLanguage()->translate($fieldName, 'fields', $entity->getEntityType()))
                );
            }
        }
    }

    protected function validateFile(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!empty($fieldData['fileTypeId']) && $entity->isAttributeChanged($fieldName . 'Id') && !empty($entity->get($fieldName . 'Id'))) {
            $file = $this->getEntityManager()->getRepository('File')->get($entity->get($fieldName . 'Id'));
            if (!empty($file) && $file->get('typeId') !== $fieldData['fileTypeId']) {
                throw new BadRequest(
                    sprintf($this->getLanguage()->translate('fileIsInvalid', 'exceptions'), $this->getLanguage()->translate($fieldName, 'fields', $entity->getEntityType()))
                );
            }
        }
    }

    protected function validateRangeValue(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (empty($fieldData['mainField'])) {
            return;
        }

        $type = $entity->entityDefs['fields'][$fieldData['mainField']]['type'] ?? $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'fields', $fieldData['mainField'], 'type']);
        if (!in_array($type, ['rangeInt', 'rangeFloat'])) {
            return;
        }

        $fromName = $fieldData['mainField'] . 'From';
        $toName   = $fieldData['mainField'] . 'To';

        if (!$entity->isAttributeChanged($fromName) && !$entity->isAttributeChanged($toName)) {
            return;
        }

        if ($entity->get($toName) !== null && $entity->get($fromName) !== null && $entity->get($fromName) > $entity->get($toName)) {
            $fieldLabel = $this->getLanguage()->translate($toName, 'fields', $entity->getEntityType());
            $message    = str_replace(['{field}', '{value}'], [$fieldLabel, $entity->get($fromName)], $this->getLanguage()->translate('fieldShouldBeGreater', 'messages', 'Global'));
            throw new BadRequest($message);
        }
    }

    protected function validateInt(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        $value = $entity->get($fieldName);

        if (is_int($value)) {
            if (($fieldData['dbType'] ?? null) === 'bigint') {
                $min = $fieldData['min'] ?? PHP_INT_MIN;
                $max = $fieldData['max'] ?? PHP_INT_MAX;
            } else {
                $min = $fieldData['min'] ?? -2147483648;
                $max = $fieldData['max'] ?? 2147483647;
            }

            if ($value < $min || $value > $max) {
                $label = $fieldData['detailViewLabel'] ?? $fieldData['label'] ?? $this->getLanguage()->translate($fieldName, 'fields', $entity->getEntityType());

                throw new BadRequest(
                    sprintf($this->getLanguage()->translate('integerValueValidationFailed', 'exceptions'), $label, $min, $max)
                );
            }
        }

        $this->validateRangeValue($entity, $fieldName, $fieldData);
    }

    protected function validateFloat(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        $this->validateRangeValue($entity, $fieldName, $fieldData);

        if (isset($fieldData['amountOfDigitsAfterComma']) && !empty($entity->get($fieldName))) {
            $roundValue = $this->roundValueUsingAmountOfDigitsAfterComma($entity->get($fieldName), $fieldData['amountOfDigitsAfterComma']);
            $entity->set($fieldName, (float)$roundValue);
        }
    }

    protected function validateEnum(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        if (!isset($fieldData['view']) && $entity->isAttributeChanged($fieldName) && !empty($entity->get($fieldName))) {
            $fieldOptions = $fieldData['options'];
            if (empty($fieldOptions) && !empty($fieldData['groupOptions'])) {
                $fieldOptions = [];
                foreach ($fieldData['groupOptions'] as $group) {
                    $fieldOptions = array_merge($fieldOptions, $group['options'] ?? []);
                }
            }
            if (empty($fieldOptions) && $fieldData['type'] === 'multiEnum' || !empty($fieldData['relationVirtualField'])) {
                return;
            }

            $value = $entity->get($fieldName);

            if ($fieldData['type'] == 'enum') {
                $value = [$value];
            }

            if (!is_array($value)) {
                return;
            }

            foreach ($value as $v) {
                if (!in_array($v, $fieldOptions)) {
                    throw new BadRequest(
                        sprintf(
                            $this->getLanguage()->translate('noSuchOptions', 'exceptions', 'Global'), $v,
                            $this->getLanguage()->translate($fieldName, 'fields', $entity->getEntityType())
                        )
                    );
                }
            }
        }
    }

    protected function validateMultiEnum(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        $this->validateEnum($entity, $fieldName, $fieldData);
    }

    protected function validateDate(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        if (!empty($date = $entity->get($fieldName)) && !preg_match("/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/", $date)) {
            throw new BadRequest(
                sprintf($this->getLanguage()->translate('dateIsInvalid', 'exceptions'), $this->getLanguage()->translate($fieldName, 'fields', $entity->getEntityType()))
            );
        }
    }

    protected function validateDateTime(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        if (!empty($datetime = $entity->get($fieldName)) && !preg_match("/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])\s(0[0-9]|1[0-9]|2[0-3]):([0-5][0-9]):([0-5][0-9])$/", $datetime)) {
            throw new BadRequest(
                sprintf($this->getLanguage()->translate('datetimeIsInvalid', 'exceptions'), $this->getLanguage()->translate($fieldName, 'fields', $entity->getEntityType()))
            );
        }
    }

    protected function prepareFieldTypeMultiEnum(Entity $entity, string $fieldName, array $fieldData): void
    {
        $this->prepareFieldTypeArray($entity, $fieldName, $fieldData);
    }

    protected function prepareFieldTypeArray(Entity $entity, string $fieldName, array $fieldData): void
    {
        $value = $entity->get($fieldName);
        if (is_array($value)) {
            $value = array_values(array_unique($value));
            $entity->set($fieldName, $value);
        }
    }

    protected function prepareFieldTypeWysiwyg(Entity $entity, string $fieldName, array $fieldData): void
    {
        if ($entity->isAttributeChanged($fieldName) && !empty($fieldData['htmlSanitizerId']) && !empty($entity->get($fieldName))) {
            /** @var \Atro\Core\Templates\Entities\ReferenceData $htmlSanitizer */
            $htmlSanitizer = $this->getEntityManager()->getRepository('HtmlSanitizer')->get($fieldData['htmlSanitizerId']);

            /** @var \Atro\Core\Utils\HTMLSanitizer $htmlSanitizerUtil */
            $htmlSanitizerUtil = $this->container->get('htmlSanitizer');

            $safeHtml = $htmlSanitizerUtil->sanitize($entity->get($fieldName), $htmlSanitizer->get('configuration'));
            $entity->set($fieldName, $safeHtml);
        }
    }

    protected function prepareFieldTypeVarchar(Entity $entity, string $fieldName, array $fieldData): void
    {
        if ($entity->isAttributeChanged($fieldName) && !empty($fieldData['trim']) && !empty($value = $entity->get($fieldName))) {
            $entity->set($fieldName, trim($value));
        }
    }

    protected function prepareFieldTypeEmail(Entity $entity, string $fieldName, array $fieldData): void
    {
        $this->prepareFieldTypeVarchar($entity, $fieldName, $fieldData);
    }

    protected function roundValueUsingAmountOfDigitsAfterComma($value, $amountOfDigitsAfterComma)
    {
        if (empty($value) || empty($amountOfDigitsAfterComma)) {
            return $value;
        }

        $roundedValue = number_format((float)$value, $amountOfDigitsAfterComma, '.', '');

        return (float)$roundedValue;
    }

    protected function validateVarchar(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        if (!empty($fieldData['notNull']) && $entity->get($fieldName) === null) {
            $entity->set($fieldName, '');
        }

        if (!empty($fieldData['len'])) {
            $fieldData['maxLength'] = (int)$fieldData['len'];
        }

        $this->validateText($entity, $fieldName, $fieldData);

        if (!empty($fieldData['unitIdField']) && !empty($fieldData['measureId'])) {
            $unit = $this->getEntityManager()->getRepository('Unit')
                ->where([
                    'id'        => $entity->get($fieldName),
                    'measureId' => $fieldData['measureId']
                ])
                ->findOne();

            if (empty($unit)) {
                $fieldLabel = $this->getLanguage()->translate($fieldName, 'fields', $entity->getEntityType());
                throw new BadRequest(sprintf($this->getLanguage()->translate('noSuchUnit', 'exceptions', 'Global'), $entity->get($fieldName), $fieldLabel));
            }

            /**
             * Convert unit values
             */
            if (!empty($convertTo = $unit->get('convertTo'))) {
                /** @var \Espo\Repositories\Measure $measureRepository */
                $measureRepository = $this->getEntityManager()->getRepository('Measure');

                $mainField = $fieldData['mainField'];

                $mainFieldDefs = $entity->entityDefs['fields'][$mainField] ?? $this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', $mainField]);
                switch ($mainFieldDefs['type']) {
                    case 'rangeInt':
                        $allUnits = $measureRepository->convertMeasureUnit($entity->get($mainField . 'From'), $unit->get('measureId'), $unit->get('id'));
                        $val      = number_format((float)$allUnits[$convertTo->get('name')], 0);
                        $entity->set($mainField . 'From', (int)$val);

                        $allUnits = $measureRepository->convertMeasureUnit($entity->get($mainField . 'To'), $unit->get('measureId'), $unit->get('id'));
                        $val      = number_format((float)$allUnits[$convertTo->get('name')], 0);
                        $entity->set($mainField . 'To', (int)$val);
                        break;
                    case 'rangeFloat':
                        $allUnits = $measureRepository->convertMeasureUnit($entity->get($mainField . 'From'), $unit->get('measureId'), $unit->get('id'));
                        $val      = $allUnits[$convertTo->get('name')];
                        if (isset($mainFieldDefs['amountOfDigitsAfterComma'])) {
                            $val = number_format((float)$val, $mainFieldDefs['amountOfDigitsAfterComma']);
                        }
                        $entity->set($mainField . 'From', (float)$val);

                        $allUnits = $measureRepository->convertMeasureUnit($entity->get($mainField . 'To'), $unit->get('measureId'), $unit->get('id'));
                        $val      = $allUnits[$convertTo->get('name')];
                        if (isset($mainFieldDefs['amountOfDigitsAfterComma'])) {
                            $val = number_format((float)$val, $mainFieldDefs['amountOfDigitsAfterComma']);
                        }
                        $entity->set($mainField . 'To', (float)$val);
                        break;
                    case 'int':
                        $allUnits = $measureRepository->convertMeasureUnit($entity->get($mainField), $unit->get('measureId'), $unit->get('id'));
                        $val      = number_format((float)$allUnits[$convertTo->get('name')], 0);
                        $entity->set($mainField, (int)$val);
                        break;
                    case 'float':
                        $allUnits = $measureRepository->convertMeasureUnit($entity->get($mainField), $unit->get('measureId'), $unit->get('id'));
                        $val      = $allUnits[$convertTo->get('name')];
                        if (isset($mainFieldDefs['amountOfDigitsAfterComma'])) {
                            $val = number_format($val, $mainFieldDefs['amountOfDigitsAfterComma']);
                        }
                        $entity->set($mainField, (float)$val);
                        break;
                }

                $entity->set($mainField . 'UnitId', $convertTo->get('id'));
            }
        }
    }

    protected function validateText(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        if (!isset($fieldData['maxLength'])) {
            return;
        }

        $countBytesInsteadOfCharacters = (bool)$entity->get('countBytesInsteadOfCharacters');
        $fieldValue                    = (string)$entity->get($fieldName);
        $length                        = $countBytesInsteadOfCharacters ? strlen($fieldValue) : mb_strlen($fieldValue);

        $maxLength = (int)$fieldData['maxLength'];

        if ($length > $maxLength) {
            $fieldLabel = $entity->entityDefs['fields'][$fieldName]['label'] ?? $this->getLanguage()->translate($fieldName, 'fields', $entity->getEntityType());
            throw new BadRequest(sprintf($this->getLanguage()->translate('maxLengthIsExceeded', 'exceptions', 'Global'), $fieldLabel, $maxLength, $length));
        }
    }

    protected function validateWysiwyg(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        $this->validateText($entity, $fieldName, $fieldData);
    }

    protected function validateBool(Entity $entity, string $fieldName, array $fieldData): void
    {
        if (!$entity->isAttributeChanged($fieldName)) {
            return;
        }

        if ($entity->get($fieldName) !== null) {
            $entity->set($fieldName, !empty($entity->get($fieldName)));
        } elseif (!isset($fieldData['notNull']) || $fieldData['notNull'] === true) {
            $entity->set($fieldName, !empty($fieldData['default']));
        }
    }

    protected function getLanguage(): Language
    {
        return $this->container->get('language');
    }

    /**
     * @param Entity $entity
     * @param array  $options
     */
    protected function beforeSave(Entity $entity, array $options = [])
    {
        parent::beforeSave($entity, $options);

        $this->prepareFieldsByType($entity);
        $this->prepareRelationSortOrderFields($entity);

        if (empty($options['skipAll'])) {
            $this->validateFieldsByType($entity);
        }

        // dispatch an event
        $this->dispatch('beforeSave', $entity, $options);
    }

    /**
     * @param Entity $entity
     * @param array  $options
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        if (!$this->processFieldsAfterSaveDisabled && empty($options['skipProcessFieldsAfterSave'])) {
            $this->processSpecifiedRelationsSave($entity, $options);
            if (empty($entity->skipProcessFileFieldsSave)) {
                $this->processFileFieldsSave($entity);
            }
            $this->processWysiwygFieldsSave($entity);
        }

        $this->updateModifiedAtForIntermediateEntities($entity);

        // dispatch an event
        $this->dispatch('afterSave', $entity, $options);
    }

    protected function updateModifiedAtForIntermediateEntities(Entity $entity): void
    {
        if (!$entity->shouldApplyUpdatedFields()) {
            return;
        }

        foreach ($this->getModifiedExtendedLinks() as $link => $onRelatedChange) {
            if ($entity->getRelationType($link) !== Entity::BELONGS_TO) {
                if ($onRelatedChange) {
                    $this->updateModifiedAtOfRelated($entity, $link);
                }
                continue;
            }

            $isMoved = !$entity->isNew() && $entity->isAttributeChanged($link . 'Id');
            if ($onRelatedChange || $isMoved || $entity->isNew()) {
                $this->updateModifiedAtOfRelated($entity, $link);
            }

            if ($isMoved) {
                $this->updateModifiedAtOfRecord((string)$entity->getRelationParam($link, 'entity'), $entity->getFetched($link . 'Id'));
            }
        }
    }

    protected function getModifiedExtendedLinks(): array
    {
        $result = [];
        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'links'], []) as $link => $defs) {
            if (empty($defs['entity']) || empty($defs['foreign'])) {
                continue;
            }

            $fieldDefs = $this->getMetadata()->get(['entityDefs', $defs['entity'], 'fields', $defs['foreign']], []);
            if (($fieldDefs['type'] ?? null) === 'linkMultiple' && !empty($fieldDefs['modifiedExtendedEnabled'])) {
                $result[$link] = !empty($fieldDefs['modifiedExtendedOnRelatedChange']);
            }
        }

        return $result;
    }

    public function save(Entity $entity, array $options = [])
    {
        $nowString = date('Y-m-d H:i:s');
        $user      = $this->getEntityManager()->getUser();

        if ($entity->isNew()) {
            if (!$entity->has('id')) {
                $entity->set('id', $this->generateId());
            } elseif ($entity->getAttributeParam('deleted', 'type') === 'bool') {
                $qb = $this->getConnection()->createQueryBuilder()
                    ->delete($this->getConnection()->quoteIdentifier($this->getMapper()->toDb($entity->getEntityType())))
                    ->where('id = :id')
                    ->andWhere('deleted = :true')
                    ->setParameter('id', $entity->id)
                    ->setParameter('true', true, ParameterType::BOOLEAN);
                try {
                    $qb->executeQuery();
                } catch (\Throwable $e) {
                }
            }
            if ($entity->hasAttribute('createdAt') && empty($entity->get('createdAt'))) {
                $entity->set('createdAt', $nowString);
            }
            if ($entity->hasAttribute('createdById') && $user) {
                $entity->set('createdById', $user->get('id'));
            }
        }

        if (($entity->hasAttribute('modifiedAt')) && $entity->shouldApplyUpdatedFields() && ($entity->isNew() ? empty($entity->get('modifiedAt')) : !$entity->isAttributeChanged('modifiedAt'))) {
            $entity->set('modifiedAt', $nowString);
        }

        if ($entity->hasAttribute('modifiedById') && $entity->shouldApplyUpdatedFields() && $user) {
            $entity->set('modifiedById', $user->get('id'));
            $entity->set('modifiedByName', $user->get('name'));
        }

        return parent::save($entity, $options);
    }

    public function completeDeferredSave(Entity $entity, array $options = []): void
    {
        $this->afterSave($entity, $options);

        if ($entity->isNew()) {
            $entity->setIsNew(false);
            $entity->setAsFetched();
        } elseif ($entity->isFetched()) {
            $entity->updateFetchedValues();
        }

        if ($entity->get('id') !== null) {
            $this->putToCache($entity->get('id'), $entity);
        }
    }

    public function generateId(): string
    {
        return IdGenerator::uuid();
    }

    protected function getFieldByTypeList($type)
    {
        return $this->getFieldManagerUtil()->getFieldByTypeList($this->entityType, $type);
    }

    protected function processFileFieldsSave(Entity $entity)
    {
        foreach ($entity->getRelations() as $name => $defs) {
            if (!isset($defs['type']) || !isset($defs['entity'])) {
                continue;
            }
            if (!($defs['type'] === $entity::BELONGS_TO && $defs['entity'] === 'Attachment')) {
                continue;
            }

            $attribute = $name . 'Id';
            if (!$entity->hasAttribute($attribute)) {
                continue;
            }
            if (!$entity->get($attribute)) {
                continue;
            }
            if (!$entity->isAttributeChanged($attribute)) {
                continue;
            }

            $attachment = $this->getEntityManager()->getEntity('Attachment', $entity->get($attribute));
            if (!$attachment || !empty($attachment->get('relatedId'))) {
                continue;
            }
            $attachment->set(array(
                'relatedId'   => $entity->id,
                'relatedType' => $entity->getEntityType()
            ));
            $this->getEntityManager()->saveEntity($attachment);
        }
    }

    protected function processWysiwygFieldsSave(Entity $entity)
    {
        if (!$entity->isNew()) {
            return;
        }

        $fieldsDefs = $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'fields'], []);
        foreach ($fieldsDefs as $field => $defs) {
            if (!empty($defs['type']) && $defs['type'] === 'wysiwyg') {
                $content = $entity->get($field);
                if (!$content) {
                    continue;
                }
                if (preg_match_all("/\?entryPoint=download&amp;id=([^&=\"']+)/", $content, $matches)) {
                    if (!empty($matches[1]) && is_array($matches[1])) {
                        foreach ($matches[1] as $id) {
                            $attachment = $this->getEntityManager()->getEntity('Attachment', $id);
                            if ($attachment) {
                                if (!$attachment->get('relatedId')) {
                                    $attachment->set([
                                        'relatedId'   => $entity->id,
                                        'relatedType' => $entity->getEntityType()
                                    ]);
                                    $this->getEntityManager()->saveEntity($attachment);
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    protected function processSpecifiedRelationsSave(Entity $entity, array $options = array())
    {
        $relationTypeList = [$entity::HAS_MANY, $entity::MANY_MANY, $entity::HAS_CHILDREN];
        foreach ($entity->getRelations() as $name => $defs) {
            if (in_array($defs['type'], $relationTypeList)) {
                $fieldName         = $name . 'Ids';
                $columnsFieldsName = $name . 'Columns';
                $columnData        = new \stdClass();

                if (property_exists($entity, '_input')) {
                    if (!empty($entity->_input->_duplicatingEntityId) && in_array($name, $this->getMetadata()->get(['scopes', $entity->getEntityType(), 'duplicatableRelations'], []))) {
                        continue;
                    }

                    if (property_exists($entity->_input, $columnsFieldsName)) {
                        $columnData = $entity->_input->$columnsFieldsName;
                    }
                }

                if ($entity->has($fieldName) || $entity->has($columnsFieldsName)) {
                    if ($this->getMetadata()->get("entityDefs." . $entity->getEntityType() . ".fields.{$name}.noSave")) {
                        continue;
                    }

                    if ($entity->has($fieldName)) {
                        $specifiedIds = array_unique($entity->get($fieldName) ?? []);
                    } else {
                        $specifiedIds = [];
                        foreach ($entity->get($columnsFieldsName) as $id => $d) {
                            $specifiedIds[] = $id;
                        }
                    }
                    if (is_array($specifiedIds)) {
                        $toRemoveIds         = [];
                        $existingIds         = [];
                        $toUpdateIds         = [];
                        $existingColumnsData = new \stdClass();

                        $defs    = [];
                        $columns = $this->getMetadata()->get("entityDefs." . $entity->getEntityType() . ".fields.{$name}.columns");
                        if (!empty($columns)) {
                            $columnData                = $entity->get($columnsFieldsName);
                            $defs['additionalColumns'] = $columns;
                        }

                        $foreignCollection = $entity->get($name, array_merge($defs, ['disableCache' => true]));
                        if ($foreignCollection) {
                            foreach ($foreignCollection as $foreignEntity) {
                                $existingIds[] = $foreignEntity->id;
                                if (!empty($columns)) {
                                    $data = new \stdClass();
                                    foreach ($columns as $columnName => $columnField) {
                                        $foreignId         = $foreignEntity->id;
                                        $data->$columnName = $foreignEntity->get($columnField);
                                    }
                                    $existingColumnsData->$foreignId = $data;
                                    if (!$entity->isNew()) {
                                        $entity->setFetched($columnsFieldsName, $existingColumnsData);
                                    }
                                }

                            }
                        }

                        if (!$entity->isNew()) {
                            if ($entity->has($fieldName)) {
                                $entity->setFetched($fieldName, $existingIds);
                            }
                            if ($entity->has($columnsFieldsName) && !empty($columns)) {
                                $entity->setFetched($columnsFieldsName, $existingColumnsData);
                            }
                        }

                        foreach ($existingIds as $id) {
                            if (!in_array($id, $specifiedIds)) {
                                $toRemoveIds[] = $id;
                            } else {
                                if (!empty($columns)) {
                                    foreach ($columns as $columnName => $columnField) {
                                        if (isset($columnData->$id) && is_object($columnData->$id)) {
                                            if (
                                                property_exists($columnData->$id, $columnName)
                                                && (
                                                    !property_exists($existingColumnsData->$id, $columnName)
                                                    || $columnData->$id->$columnName !== $existingColumnsData->$id->$columnName
                                                )
                                            ) {
                                                $toUpdateIds[] = $id;
                                            }
                                        }
                                    }
                                }
                            }
                        }

                        foreach ($toRemoveIds as $id) {
                            $this->unrelate($entity, $name, $id, $options);
                        }

                        foreach ($specifiedIds as $id) {
                            if (!in_array($id, $existingIds)) {
                                $data = null;
                                if (isset($columnData->$id)) {
                                    $data = $columnData->$id;
                                }
                                if ($name === 'teams') {
                                    $data = ['entityType' => $entity->getEntityName()];
                                }
                                try {
                                    $this->relate($entity, $name, $id, $data, array_merge($options, ['ignoreDuplicate' => true]));
                                } catch (NotUnique $e) {
                                }
                            }
                        }

                        if (!empty($columns)) {
                            foreach ($toUpdateIds as $id) {
                                $data = $columnData->$id;
                                $this->updateRelation($entity, $name, $id, $data);
                            }
                        }

                        $sortField = $this->getMetadata()->get(['entityDefs', $entity->getEntityType(), 'links', $name, 'sortField']);
                        if (!empty($sortField)) {
                            $this->saveRelationSortOrder($entity, $name, $sortField, array_values($specifiedIds));
                        }

                        if (!empty($toRemoveIds) || !empty($toUpdateIds) || !empty(array_diff($specifiedIds, $existingIds))) {
                            $entity->get($name, array_merge($defs, ['disableCache' => true]));
                        }
                    }
                }
            }
        }
    }

    protected function prepareRelationSortOrderFields(Entity $entity): void
    {
        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $field => $fieldDefs) {
            if (empty($fieldDefs['relationSortOrder']['entity']) || empty($fieldDefs['relationSortOrder']['link'])) {
                continue;
            }

            $key = $this->getRelationSortOrderKey($fieldDefs['relationSortOrder']['entity'], $fieldDefs['relationSortOrder']['link']);
            if ($key === null || empty($entity->get($key))) {
                continue;
            }

            if ($entity->isNew()) {
                if ($entity->get($field) !== null) {
                    continue;
                }
            } elseif (!$entity->isAttributeChanged($key) || $entity->isAttributeChanged($field)) {
                continue;
            }

            $last = $this
                ->select(['id', $field])
                ->where([$key => $entity->get($key), "$field!=" => null])
                ->order($field, 'DESC')
                ->findOne();

            $entity->set($field, empty($last) ? 10 : (int)$last->get($field) + 10);
        }
    }

    public function fillEmptyRelationSortOrder(string $entityName, string $link, string $sortField): void
    {
        $key = $this->getRelationSortOrderKey($entityName, $link);
        if ($key === null) {
            return;
        }

        $connection = $this->getConnection();
        $table      = $connection->quoteIdentifier($this->getMapper()->toDb($this->entityType));
        $keyColumn  = $connection->quoteIdentifier($this->getMapper()->toDb($key));
        $sortColumn = $connection->quoteIdentifier($this->getMapper()->toDb($sortField));

        $qb = $connection->createQueryBuilder()
            ->select('id', "$keyColumn AS group_id", "$sortColumn AS sort_order")
            ->from($table)
            ->where('deleted = :false')
            ->andWhere("$keyColumn IS NOT NULL")
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->orderBy($keyColumn)
            ->addOrderBy('id');

        foreach ($this->getRelationConditions($entityName, $link) as $field => $value) {
            $parameter = 'condition' . ucfirst($field);
            $qb->andWhere($connection->quoteIdentifier($this->getMapper()->toDb($field)) . " = :$parameter")
                ->setParameter($parameter, $value);
        }

        $rows = $qb->fetchAllAssociative();

        $positions = [];
        foreach ($rows as $row) {
            $group = (string)$row['group_id'];
            $positions[$group] = max($positions[$group] ?? 0, (int)$row['sort_order']);
        }

        foreach ($rows as $row) {
            if ($row['sort_order'] !== null) {
                continue;
            }

            $group = (string)$row['group_id'];
            $positions[$group] += 10;

            $connection->createQueryBuilder()
                ->update($table)
                ->set($sortColumn, ':sortOrder')
                ->where('id = :id')
                ->setParameter('sortOrder', $positions[$group], ParameterType::INTEGER)
                ->setParameter('id', $row['id'])
                ->executeStatement();
        }
    }

    protected function getRelationConditions(string $entityName, string $link): array
    {
        $seed = $this->getEntityManager()->getEntity($entityName);
        if (empty($seed) || !$seed->hasRelation($link) || $seed->getRelationType($link) !== Entity::MANY_MANY) {
            return [];
        }

        return $seed->getRelationParam($link, 'conditions') ?? [];
    }

    protected function getRelationSortOrderKey(string $entityName, string $link): ?string
    {
        $seed = $this->getEntityManager()->getEntity($entityName);
        if (empty($seed) || !$seed->hasRelation($link)) {
            return null;
        }

        switch ($seed->getRelationType($link)) {
            case Entity::MANY_MANY:
                return $seed->getRelationParam($link, 'midKeys')[0] ?? null;
            case Entity::HAS_MANY:
                return $seed->getRelationParam($link, 'foreignKey') ?? $seed->getRelationParam($link, 'foreign') . 'Id';
        }

        return null;
    }

    protected function saveRelationSortOrder(Entity $entity, string $link, string $sortField, array $ids): void
    {
        switch ($entity->getRelationType($link)) {
            case Entity::MANY_MANY:
                [$nearKey, $distantKey] = $entity->getRelationParam($link, 'midKeys');

                $collection = $this->getEntityManager()
                    ->getRepository(ucfirst($entity->getRelationParam($link, 'relationName')))
                    ->where(array_merge(
                        $entity->getRelationParam($link, 'conditions') ?? [],
                        [$nearKey => $entity->get($entity->getRelationParam($link, 'key') ?? 'id')]
                    ))
                    ->order($sortField)
                    ->find();
                break;
            case Entity::HAS_MANY:
                $distantKey = 'id';
                $foreignKey = $entity->getRelationParam($link, 'foreignKey') ?? $entity->getRelationParam($link, 'foreign') . 'Id';

                $collection = $this->getEntityManager()
                    ->getRepository($entity->getRelationParam($link, 'entity'))
                    ->where([$foreignKey => $entity->get('id')])
                    ->order($sortField)
                    ->find();
                break;
            default:
                return;
        }

        $records    = [];
        $currentIds = [];
        foreach ($collection as $record) {
            $id = (string)$record->get($distantKey);
            if (isset($records[$id])) {
                return;
            }
            $records[$id] = $record;
            $currentIds[] = $id;
        }

        $sortedIds = [];
        foreach ($ids as $id) {
            if (isset($records[(string)$id])) {
                $sortedIds[] = (string)$id;
            }
        }

        if ($sortedIds === $currentIds) {
            return;
        }

        foreach ($sortedIds as $k => $id) {
            $sortOrder = ($k + 1) * 10;
            if ($records[$id]->get($sortField) === $sortOrder) {
                continue;
            }

            $records[$id]->set($sortField, $sortOrder);
            $this->getEntityManager()->saveEntity($records[$id]);
        }
    }

    /**
     * @deprecated
     */
    protected function assignmentNotifications(Entity $entity): void
    {
    }

    /**
     * @deprecated
     */
    protected function createOwnNotification(Entity $entity, ?string $userId): void
    {
    }

    /**
     * @deprecated
     */
    protected function createAssignmentNotification(Entity $entity, ?string $userId): void
    {
    }

    /**
     * @deprecated
     */
    protected function getOwnNotificationMessageData(Entity $entity): array
    {
        return [];
    }

    /**
     * @deprecated
     */
    protected function getAssignmentNotificationMessageData(Entity $entity): array
    {
        return $this->getOwnNotificationMessageData($entity);
    }

    /**
     * Dispatch an event
     *
     * @param string $action
     * @param Entity $entity
     * @param array  $options
     * @param mixed  $arg1
     * @param mixed  $arg2
     * @param mixed  $arg3
     */
    private function dispatch(string $action, Entity $entity, $options, $arg1 = null, $arg2 = null, $arg3 = null)
    {
        $event = new Event(
            [
                'entityType'     => $this->entityType,
                'entity'         => $entity,
                'options'        => $options,
                'relationName'   => $arg1,
                'relationParams' => $arg2,
                'relationData'   => $arg2,
                'foreign'        => $arg3,
            ]
        );

        // dispatch an event
        $this->container->get('eventManager')->dispatch('Entity', $action, $event);
    }

    public function getDbal(): Connection
    {
        return $this->container->get('dbal');
    }

    /**
     * @return Connection
     * @deprecated use getDbal() instead
     */
    public function getConnection(): Connection
    {
        return $this->getDbal();
    }

    protected function getPendingEntityActionManager(): PendingEntityActionManager
    {
        return $this->container->get(PendingEntityActionManager::class);
    }

    public function updateModifiedAt(string $id): void
    {
        $this->updateModifiedAtWhere('id = :id', ['id' => $id]);
        $this->getMemoryStorage()->delete($this->getCacheKey($id));
    }

    protected function updateModifiedAtOfRelated(Entity $entity, string $link): void
    {
        $entityName = (string)$entity->getRelationParam($link, 'entity');
        if (!$this->hasModifiedAt($entityName)) {
            return;
        }

        $repository = $this->getEntityManager()->getRepository($entityName);
        $mapper = $this->getMapper();
        $keys = $mapper->getKeys($entity, $link);

        switch ($entity->getRelationType($link)) {
            case Entity::BELONGS_TO:
                if (!empty($id = $entity->get($keys['key']))) {
                    $repository->updateModifiedAt($id);
                }
                break;
            case Entity::HAS_MANY:
            case Entity::HAS_ONE:
                $repository->updateModifiedAtWhere($mapper->toDb($keys['foreignKey']) . ' = :id', ['id' => $entity->get('id')]);
                break;
            case Entity::MANY_MANY:
                $relationTable = $this->getDbal()->quoteIdentifier($mapper->toDb($entity->getRelationParam($link, 'relationName')));
                $repository->updateModifiedAtWhere(
                    "id IN (SELECT {$mapper->toDb($keys['distantKey'])} FROM $relationTable WHERE {$mapper->toDb($keys['nearKey'])} = :id AND deleted = :false)",
                    ['id' => $entity->get('id'), 'false' => false]
                );
                break;
        }
    }

    protected function updateModifiedAtOfRecord(string $entityName, ?string $id): void
    {
        if (!empty($id) && $this->hasModifiedAt($entityName)) {
            $this->getEntityManager()->getRepository($entityName)->updateModifiedAt($id);
        }
    }

    protected function hasModifiedAt(string $entityName): bool
    {
        return !empty($this->getMetadata()->get(['entityDefs', $entityName, 'fields', 'modifiedAt']));
    }

    protected function updateModifiedAtWhere(string $where, array $parameters): void
    {
        $qb = $this->getDbal()->createQueryBuilder()
            ->update($this->getDbal()->quoteIdentifier($this->getMapper()->toDb($this->entityType)))
            ->set('modified_at', ':modifiedAt')
            ->where($where)
            ->setParameter('modifiedAt', date('Y-m-d H:i:s'));

        $user = $this->getEntityManager()->getUser();
        if (!empty($user) && !empty($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', 'modifiedBy']))) {
            $qb->set('modified_by_id', ':modifiedById')->setParameter('modifiedById', $user->get('id'));
        }

        foreach ($parameters as $name => $value) {
            $qb->setParameter($name, $value, is_bool($value) ? ParameterType::BOOLEAN : ParameterType::STRING);
        }

        $qb->executeStatement();
    }

    public function calculateScriptFields(Entity $entity, $save = true): bool
    {
        $currentUser = $this->getEntityManager()->getUser();
        $systemUser  = $currentUser !== null
            ? $currentUser->getSystemUser()
            : $this->getEntityManager()->getRepository('User')->getGlobalSystemUser();
        $userChanged = $currentUser === null || $currentUser->get('id') !== $systemUser->get('id');

        if ($userChanged) {
            $this->getEntityManager()->setUser($systemUser);
            $this->container->get(UserContext::class)->set($systemUser);
        }

        try {
            $updated = false;
            foreach ($entity->entityDefs['fields'] as $field => $fieldDefs) {
                $fieldDefs = $entity->entityDefs['fields'][$field];

                if (!empty($fieldDefs['type']) && $fieldDefs['type'] === 'script' && !empty($fieldDefs['script'])) {
                    $contents = $this->container->get('twig')
                        ->renderTemplate($fieldDefs['script'], ['entity' => $entity], $fieldDefs['outputType']);

                    if ($entity->get($field) === $contents) {
                        continue;
                    }

                    $entity->set($field, $contents);
                    $updated = true;
                }

            }

            if ($updated && $save) {
                $this->save($entity, ['recalculatingScriptFields' => true]);
            }

            return $updated;
        } finally {
            if ($userChanged && $currentUser !== null) {
                $this->getEntityManager()->setUser($currentUser);
                $this->container->get(UserContext::class)->set($currentUser);
            }
        }
    }

    public function clearEntityField(string $field): void
    {
        $table  = Util::toUnderScore(lcfirst($this->entityType));
        $conn   = $this->getEntityManager()->getConnection();
        $column = $this->getEntityManager()->getMapper()->toDb($field);

        $conn->createQueryBuilder()
            ->update($conn->quoteIdentifier($table))
            ->set($column, ':null')
            ->where("$column is NOT NULL AND deleted=:false")
            ->setParameter('null', null, ParameterType::NULL)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->executeQuery();
    }

    protected function whereNotDeleted(QueryBuilder $qb, string $alias): void
    {
        $qb->andWhere("$alias.deleted = :false")
            ->setParameter('false', false, ParameterType::BOOLEAN);
    }

    public function getEntitiesIdsWithNullScriptFields(int $offset = 0, int $limit = 2000): array
    {
        // we build the query to retrieve record with at least one script field null or one null attribute values;
        $table = Util::toUnderScore($this->entityType);
        $qb    = $this->getConnection()->createQueryBuilder()
            ->select('t.id')
            ->from($this->getConnection()->quoteIdentifier($table), 't')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->distinct()
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('true', true, ParameterType::BOOLEAN);

        $this->whereNotDeleted($qb, 't');

        $conditions = [];

        foreach ($this->getMetadata()->get(['entityDefs', $this->entityType, 'fields'], []) as $field => $fieldDefs) {
            if (!empty($fieldDefs['supertypeField'])) {
                continue;
            }
            if (!empty($fieldDefs['type']) && $fieldDefs['type'] === 'script' && !empty($fieldDefs['script'])) {
                $conditions[] = 't.' . $this->getEntityManager()->getMapper()->toDb($field) . ' IS NULL';
            }
        }

        if ($this->getMetadata()->get(['scopes', $this->entityType, 'hasAttribute']) && class_exists('\AdvancedDataManagement\Module')) {
            $atTable       = $table . '_attribute_value';
            $foreignColumn = Util::toUnderScore(lcfirst($this->entityType)) . "_id";
            $qb->leftJoin('t', $atTable, 'at', "t.id = at.$foreignColumn")
                ->leftJoin('at', 'attribute', 'a', 'a.id = at.attribute_id AND a.deleted = :false AND a.type = :script AND a.entity_id = :entityId')
                ->leftJoin('a', 'attribute_type_script', 'ast', 'ast.id = a.id')
                ->setParameter('script', 'script')
                ->setParameter('entityId', $this->entityType);

            /** @var \AdvancedDataManagement\AttributeFieldTypes\ScriptType $scriptType */
            $scriptType = $this->getEntityManager()->getContainer()->get(AttributeFieldConverter::class)->getFieldType('script');

            foreach (['int', 'float', 'bool', 'date', 'datetime', 'text', 'wysiwyg'] as $outputType) {
                $column = $scriptType->getColumnByOutputType($outputType);

                if (in_array($outputType, ['text', 'wysiwyg'])) {
                    if (!empty($this->getConfig()->get('isMultilangActive'))) {
                        foreach ($this->getConfig()->get('inputLanguageList', []) as $code) {
                            $langColumn   = $column . '_' . strtolower($code);
                            $conditions[] = "(ast.output_type = :$outputType AND (at.$langColumn IS NULL) AND ast.is_multilang = :true)";
                        }
                    }
                }

                $conditions[] = "(ast.output_type = :$outputType AND at.$column IS NULL )";
                $qb->setParameter($outputType, $outputType);
            }
        }

        if (empty($conditions)) {
            return [];
        }

        $qb->andWhere(join(' OR ', $conditions));

        return array_column($qb->fetchAllAssociative(), 'id');
    }

    protected function beforeRestore($id)
    {
    }

    protected function afterRestore($entity)
    {
    }

    public function createVersionForEntity(Entity $entity, string $versionName, array $data, ?string $id = null)
    {
        $this->getEntityManager()->getDbal()->createQueryBuilder()
            ->insert(Util::toUnderScore(lcfirst("{$entity->getEntityName()}Version")))
            ->values([
                'id'                                                          => ':id',
                'name'                                                        => ':name',
                Util::toUnderScore(lcfirst($entity->getEntityType())) . '_id' => ':entityId',
                'data'                                                        => ':data',
                'metadata'                                                    => ':metadata',
                'created_at'                                                  => ':now',
                'modified_at'                                                 => ':now',
                'created_by_id'                                               => ':userId',
                'modified_by_id'                                              => ':userId',
            ])
            ->setParameter('id', $id ?? IdGenerator::uuid())
            ->setParameter('name', $versionName)
            ->setParameter('entityId', $entity->get('id'))
            ->setParameter('now', date('Y-m-d H:i:s'))
            ->setParameter('userId', $this->getEntityManager()->getUser()->get('id'))
            ->setParameter('data', json_encode($data))
            ->setParameter('metadata', json_encode([
                'fields'     => $entity->fields,
                'entityDefs' => $entity->entityDefs,
                'relations'  => $entity->relations,
            ]))
            ->executeStatement();
    }

    public function getAvailableVersionsData(string $entityId): array
    {
        $entityType = $this->entityType;
        return $this->getEntityManager()->getDbal()->createQueryBuilder()
            ->select('id, name, created_at, created_by_id')
            ->from(Util::toUnderScore(lcfirst("{$entityType}Version")))
            ->where(Util::toUnderScore(lcfirst($entityType) . 'Id') . ' = :entityId')
            ->setParameter('entityId', $entityId)
            ->orderby('created_at', 'DESC')
            ->fetchAllAssociative();
    }

    public function getVersionData(string $entityId, string $versionId): array
    {
        $entityType = $this->entityType;

        return $this->getEntityManager()->getDbal()->createQueryBuilder()
            ->select('*')
            ->from(Util::toUnderScore(lcfirst("{$entityType}Version")))
            ->where('id = :id')
            ->andWhere(Util::toUnderScore(lcfirst($entityType) . 'Id') . ' = :entityId')
            ->setParameter('id', $versionId)
            ->setParameter('entityId', $entityId)
            ->fetchAssociative();
    }

    public function deleteVersion(string $entityId, string $versionId): bool
    {
        $entityType = $this->entityType;

        $this->getEntityManager()->getDbal()->createQueryBuilder()
            ->delete(Util::toUnderScore(lcfirst("{$entityType}Version")))
            ->where('id = :id')
            ->andWhere(Util::toUnderScore(lcfirst($entityType) . 'Id') . ' = :entityId')
            ->setParameter('id', $versionId)
            ->setParameter('entityId', $entityId)
            ->executeStatement();

        return true;
    }

    /** @return array<int, array{id: string, entity_id: string}> */
    public function getVersionsToDelete(?string $entityId, ?int $minCount, ?int $maxAgeDays, ?int $limit = null): array
    {
        if ($minCount === null && $maxAgeDays === null) {
            return [];
        }

        $entityType = $this->entityType;
        $table      = Util::toUnderScore(lcfirst("{$entityType}Version"));
        $fkColumn   = Util::toUnderScore(lcfirst($entityType)) . '_id';

        $conditions = [];
        $params     = ['false' => false];
        $types      = ['false' => ParameterType::BOOLEAN];

        $conditions[] = $maxAgeDays !== null ? 'created_at < :cutoff' : '1=1';
        if ($maxAgeDays !== null) {
            $params['cutoff'] = date('Y-m-d H:i:s', strtotime("-{$maxAgeDays} days"));
            $types['cutoff']  = ParameterType::STRING;
        }

        $conditions[] = $minCount !== null ? 'rnk > :min_count' : '1=1';
        if ($minCount !== null) {
            $params['min_count'] = $minCount;
            $types['min_count']  = ParameterType::INTEGER;
        }

        if ($entityId !== null) {
            $conditions[] = "{$fkColumn} = :entity_id";
            $params['entity_id'] = $entityId;
            $types['entity_id']  = ParameterType::STRING;
        }

        $sql = "SELECT id, {$fkColumn} AS entity_id FROM (
                SELECT id, {$fkColumn}, created_at,
                       ROW_NUMBER() OVER (PARTITION BY {$fkColumn} ORDER BY created_at DESC) AS rnk
                FROM {$table}
                WHERE deleted = :false
            ) ranked
            WHERE " . implode(' AND ', $conditions);

        if ($limit !== null) {
            $sql .= ' LIMIT :limit';
            $params['limit'] = $limit;
            $types['limit']  = ParameterType::INTEGER;
        }

        return $this->getEntityManager()->getDbal()->executeQuery($sql, $params, $types)->fetchAllAssociative();
    }

    public function hasPersonalDataTable(): bool
    {
        return !empty($this->getMetadata()->get(['scopes', $this->entityName, 'containsPersonalData']))
            && !empty($this->getMetadata()->get(['entityDefs', $this->entityName . 'PersonalData']));
    }

    public function getPersonalDataFields(string $id): array
    {
        if (!$this->hasPersonalDataTable()) {
            return [];
        }

        return $this->getDbal()->createQueryBuilder()
            ->select('field')
            ->from($this->getDbal()->quoteIdentifier($this->getPersonalDataTableName()))
            ->where('record_id = :recordId')
            ->setParameter('recordId', $id)
            ->fetchFirstColumn();
    }

    public function createPersonalDataRecord(string $id, string $field): void
    {
        $this->validatePersonalDataRecord($id, $field);

        if (in_array($field, $this->getPersonalDataFields($id))) {
            return;
        }

        $this->getDbal()->createQueryBuilder()
            ->insert($this->getDbal()->quoteIdentifier($this->getPersonalDataTableName()))
            ->setValue('id', ':id')
            ->setValue('record_id', ':recordId')
            ->setValue('field', ':field')
            ->setParameter('id', IdGenerator::uuid())
            ->setParameter('recordId', $id)
            ->setParameter('field', $field)
            ->executeStatement();
    }

    public function deletePersonalDataRecord(string $id, string $field): void
    {
        $this->validatePersonalDataRecord($id, $field);

        $this->getDbal()->createQueryBuilder()
            ->delete($this->getDbal()->quoteIdentifier($this->getPersonalDataTableName()))
            ->where('record_id = :recordId')
            ->andWhere('field = :field')
            ->setParameter('recordId', $id)
            ->setParameter('field', $field)
            ->executeStatement();
    }

    public function erasePersonalData(ErasureDataDTO $data): void
    {
        if ($data->isProcessed()) {
            return;
        }
        $data->markProcessed();

        $entity = $data->entity;

        $erasedFields = [];
        foreach (($this->getPersonalDataFields($entity->id) ?? []) as $field) {
            $fieldDefs = $this->getMetadata()->get(['entityDefs', $this->entityType, 'fields', $field], []);

            if (empty($fieldDefs['personalData']) || empty($fieldDefs['erasureMode'])) {
                continue;
            }

            $fieldData = new ErasureFieldDataDTO($data, $field);

            $resolver = $this->getErasureResolver($fieldDefs['erasureMode']);
            if (!$resolver->supports($fieldData)) {
                throw new Error("No erasure resolver supports field '$field' of entity '$this->entityType' for record '$entity->id'.");
            }

            if ($resolver->resolve($fieldData)) {
                $erasedFields[] = $field;
            }
        }

        if (!empty($erasedFields)) {
            $entity->set('erasedAt', (new \DateTime())->format('Y-m-d H:i:s'));

            $this->getEntityManager()->saveEntity($entity, [
                'erasePersonalData'   => true,
                'erasedFields'        => $erasedFields,
                'erasedAutomatically' => $data->automatically,
            ]);
        }
    }

    protected function validatePersonalDataRecord(string $id, string $field): void
    {
        if (!$this->hasPersonalDataTable()) {
            throw new BadRequest("Entity '$this->entityName' does not contain personal data.");
        }

        $fieldDefs = $this->getMetadata()->get(['entityDefs', $this->entityName, 'fields', $field], []);
        if (empty($fieldDefs['personalData']) || empty($fieldDefs['notInEveryRecord'])) {
            throw new BadRequest("Field '$field' must be marked as 'Personal Data' and 'Not in every record'.");
        }

        if (empty($this->get($id))) {
            throw new NotFound();
        }
    }

    public function getPersonalDataTableName(): string
    {
        return $this->getEntityManager()->getMapper()->toDb($this->entityName . 'PersonalData');
    }

    protected function getErasureResolver(string $mode): AbstractErasureResolver
    {
        $className = $this->getMetadata()->get(['app', 'erasureResolvers', $mode, 'className']);
        if (empty($className) || !class_exists($className)) {
            throw new Error("Erasure resolver for erasure mode '$mode' is not registered.");
        }

        return $this->getEntityManager()->getContainer()->get($className);
    }
}
