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

use Atro\Core\Authentication\PasswordAuthentication;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\Utils\RegexUtil;
use Atro\Core\Exceptions\Conflict;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Templates\Repositories\ReferenceData;
use Atro\Core\DataManager;
use Atro\Core\Utils\Util;
use Atro\ORM\DB\RDB\Mapper;
use Atro\ORM\DB\RDB\Query\QueryConverter;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Espo\ORM\Entity as OrmEntity;

class EntityField extends ReferenceData
{
    public const NOT_PARAM_FIELDS = [
        'defaultScript',
        'name',
        'code',
        'entity',
        'customizable',
        'tooltipText',
        'data',
        '_meta',
        'supertype',
        'relationType',
        'isMirrorField',
        'foreignEntity',
        'foreignCode',
        'relationName',
        'linkMultipleField',
        'dragDropSorting',
        'dragDropSortingLocked',
        'withoutForeignField',
        'isNonComparable',
        'isDuplicatableRelation',
        'conditionalRequired',
        'conditionalRequiredForReadiness',
        'conditionalReadOnly',
        'conditionalProtected',
        'conditionalVisible',
        'conditionalDisableOptions',
    ];

    public const LINK_PARAMS_STORED_BY_NAME = ['default', 'defaultUnit'];

    public const RELATION_TYPES_WITHOUT_FOREIGN_FIELD = [
        'link'         => 'manyToOne',
        'linkMultiple' => 'manyToMany',
    ];

    protected ?array $boolFields = null;

    protected array $entitiesHasDerivatives = [];

    protected function validateDefaultValue(OrmEntity $entity): void
    {
        if (
            $entity->get('type') === 'enum'
            && ($entity->isNew() || $entity->isAttributeChanged('default') || $entity->isAttributeChanged('options') || $entity->isAttributeChanged('required'))
        ) {
            $default = $entity->get('default');
            if ($default === null || $default === '') {
                if (!empty($entity->get('required'))) {
                    throw new BadRequest($this->getLanguage()->translate('defaultEnumValueCannotBeEmpty', 'exceptions', 'EntityField'));
                }
            } elseif (!in_array($default, $entity->get('options') ?? [], true)) {
                throw new BadRequest(sprintf($this->getLanguage()->translate('defaultValueIsNotOption', 'exceptions', 'EntityField'), $default));
            }
        }

        $attributes = ['defaultUnitId'];
        if ($entity->get('type') === 'measure') {
            $attributes[] = 'defaultId';
        }

        foreach ($attributes as $attribute) {
            if (empty($unitId = $entity->get($attribute))) {
                continue;
            }

            if (!$entity->isNew() && !$entity->isAttributeChanged($attribute) && !$entity->isAttributeChanged('measureId')) {
                continue;
            }

            $unit = $this->getEntityManager()->getRepository('Unit')->get($unitId);
            if (empty($unit) || $unit->get('measureId') !== $entity->get('measureId')) {
                throw new BadRequest(sprintf($this->getLanguage()->translate('defaultUnitIsNotOfMeasure', 'exceptions', 'EntityField'), $unitId));
            }
        }
    }

    public function getParamFields(?string $subtype): array
    {
        $result = [];
        foreach ($this->getMetadata()->get(['entityDefs', (string)$subtype, 'fields'], []) as $field => $defs) {
            if (empty($defs['type']) || !empty($defs['notStorable']) || in_array($field, self::NOT_PARAM_FIELDS, true)) {
                continue;
            }
            $result[] = $field;
        }

        return $result;
    }

    protected function getEntityById($id)
    {
        $parts = explode("_", $id, 2);
        if (count($parts) !== 2) {
            return null;
        }

        $item = $this->prepareItem($parts[0], $parts[1]);
        if (!empty($item) && $this->isItemOfSubtype($item)) {
            $entity = $this->getEntityFactory()->create($this->entityName);
            $entity->set($item);
            $this->prepareVirtualBoolFields($entity);
            $entity->setAsFetched();

            return $entity;
        }

        return null;
    }

    protected function prepareItem(string $entityName, string $fieldName, ?array $fieldDefs = null, bool $allowHidden = false): ?array
    {
        if (empty($fieldDefs)) {
            $fieldDefs = $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName");
        }

        if (empty($fieldDefs)) {
            return null;
        }

        if (empty($this->getMetadata()->get("scopes.$entityName.type"))) {
            return null;
        }

        if (!empty($this->getMetadata()->get("scopes.$entityName.emHidden"))) {
            return null;
        }

        if (!$allowHidden && !empty($fieldDefs['emHidden'])) {
            return null;
        }

        unset($fieldDefs['conditionalProperties']);

        if (in_array($fieldName, ['id', 'createdAt', 'createdBy', 'modifiedAt', 'modifiedBy', 'followers'])) {
            $fieldDefs['customizable'] = false;
        }

        $fieldDefs['customizable'] = !(array_key_exists('customizable', $fieldDefs) && $fieldDefs['customizable'] === false);

        if ($this->boolFields === null) {
            $this->boolFields = [];
            foreach ($this->getMetadata()->get(['entityDefs', $this->entityName, 'fields']) as $field => $defs) {
                if ($defs['type'] === 'bool') {
                    $this->boolFields[] = $field;
                }
            }
        }

        foreach ($this->boolFields as $boolField) {
            $fieldDefs[$boolField] = !empty($fieldDefs[$boolField]);
        }

        if (in_array($fieldDefs['type'], ['link', 'linkMultiple'])) {
            $linkDefs = $this->getMetadata()->get(['entityDefs', $entityName, 'links', $fieldName], []);
            if ($fieldDefs['type'] === 'linkMultiple') {
                $fieldDefs['relationType']      = !empty($linkDefs['relationName']) ? 'manyToMany' : 'oneToMany';
                $fieldDefs['relationName']      = $linkDefs['relationName'] ?? null;
                $fieldDefs['linkMultipleField'] = empty($fieldDefs['noLoad']);

                $fieldDefs['dragDropSorting']       = !empty($linkDefs['sortField']);
                $fieldDefs['dragDropSortingLocked'] = !$this->isDragDropSortingChangeable($entityName, $fieldName, $linkDefs);
            }
            if ($fieldDefs['type'] === 'link') {
                $fieldDefs['isMirrorField'] = ($linkDefs['type'] ?? null) === 'hasOne';
                $fieldDefs['relationType'] = $fieldDefs['isMirrorField'] ? 'oneToOne' : $linkDefs['relationType'] ?? 'manyToOne';
            }
            if (!empty($linkDefs['entity'])) {
                $fieldDefs['foreignEntityId']   = $linkDefs['entity'];
                $fieldDefs['foreignEntityName'] = $this->translate($linkDefs['entity'], 'scopeNames');
            } else {
                if (!empty($fieldDefs['entity'])) {
                    $foreignScope = $this->getMetadata()->get(['scopes', $fieldDefs['entity']], []);

                    if (!empty($foreignScope) && !empty($foreignScope['type']) && $foreignScope['type'] == 'ReferenceData') {
                        $fieldDefs['foreignEntityId']   = $fieldDefs['entity'];
                        $fieldDefs['foreignEntityName'] = $this->translate($fieldDefs['entity'], 'scopeNames');
                    }
                }
            }
            $fieldDefs['foreignCode'] = $linkDefs['foreign'] ?? null;
            $fieldDefs['withoutForeignField'] = !empty($linkDefs) && empty($linkDefs['foreign']);
        }

        $label = $this->translate($fieldName, 'fields', $entityName);
        if (in_array($fieldDefs['type'], ['int', 'float', 'varchar']) && (!empty($fieldDefs['measureId']) || !empty($fieldDefs['prefixEnabled']))) {
            $label = $this->translate('combined' . ucfirst($fieldName), 'fields', $entityName);
        }

        if (in_array($fieldDefs['type'], ['enum', 'multiEnum']) && !isset($fieldDefs['options'])) {
            $fieldDefs['options'] = [];
        }

        $translatedOptions = null;
        if (in_array($fieldDefs['type'], ['enum', 'multiEnum']) && !empty($fieldDefs['options'])) {
            foreach ($fieldDefs['options'] as $option) {
                if (empty($translatedOptions)) {
                    $translatedOptions = new \stdClass();
                }
                $translatedOptions->$option = $this->getLanguage()->translateOption($option, $fieldName, $entityName);
            }
        }

        $result = array_merge($fieldDefs, [
            'id'                        => "{$entityName}_{$fieldName}",
            'code'                      => $fieldName,
            'name'                      => $label,
            'entityId'                  => $entityName,
            'entityName'                => $this->translate($entityName, 'scopeNames'),
            'tooltipText'               => $this->translate($fieldName, 'tooltips', $entityName),
            'conditionalRequired'       => $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.conditionalProperties.required"),
            'conditionalRequiredForReadiness' => $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.conditionalProperties.requiredForReadiness"),
            'conditionalReadOnly'       => $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.conditionalProperties.readOnly"),
            'conditionalProtected'      => $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.conditionalProperties.protected"),
            'conditionalVisible'        => $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.conditionalProperties.visible"),
            'conditionalDisableOptions' => $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.conditionalProperties.disableOptions"),
            'multilangField'            => $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.multilangField"),
            'entityHasDerivatives'      => $this->entityHasDerivatives($entityName),
        ]);

        if (!empty($translatedOptions)) {
            $result["translatedOptions"] = $translatedOptions;
        }

        if ($this->getMetadata()->get(['scopes', $entityName, 'enableFieldValueLock'])) {
            $result['hasFieldValueLock'] = true;
        }

        if (!empty($where = $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.where"))) {
            $result['data']['where'] = $where;
        }

        if ($fieldDefs['type'] === 'bool') {
            $result['allowNullForBool'] = $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName.notNull") === false;
        }

        foreach (self::LINK_PARAMS_STORED_BY_NAME as $param) {
            if (isset($result[$param])) {
                $result[is_array($result[$param]) ? $param . 'Ids' : $param . 'Id'] = $result[$param];
            }
        }

        if (($result['defaultValueType'] ?? null) === 'script') {
            $result['defaultScript'] = $result['default'] ?? null;
        }

        return $result;
    }

    protected function getAllItems(array $params = []): array
    {
        $this->getLanguage()->preload();

        $entities = [];

        $entityName               = null;
        $allowHidden              = !empty($params['skipEmHidden']);
        $filterExportDisabled     = false;
        $filterMassUpdateDisabled = false;
        $filterIsMultilang        = false;
        foreach ($params['whereClause'] ?? [] as $item) {
            if (!empty($item['entityId='])) {
                $entityName = $item['entityId='];
            } elseif (!empty($item['entityId'])) {
                $entityName = $item['entityId'];
            }
            if (isset($item['exportDisabled!='])) {
                $filterExportDisabled = true;
            }
            if (isset($item['massUpdateDisabled!='])) {
                $filterMassUpdateDisabled = true;
            }
            if (!empty($item['isMultilang=']) || !empty($item['isMultilang'])) {
                $filterIsMultilang = true;
            }
        }

        if (!empty($entityName)) {
            $entities[] = $entityName;
        } else {
            foreach ($this->getMetadata()->get('scopes') as $scope => $scopeDefs) {
                if (!empty($scopeDefs['emHidden'])) {
                    continue;
                }
                $entities[] = $scope;
            }
        }

        $types = null;
        foreach ($params['whereClause'] ?? [] as $v) {
            if (!empty($v['type']) && is_array($v['type'])) {
                $types = $v['type'];
            }
        }

        $items = [];
        foreach ($entities as $entityName) {
            if (empty($this->getMetadata()->get("scopes.$entityName.type"))) {
                continue;
            }

            if (!$filterIsMultilang) {
                $items[] = [
                    'id'          => "{$entityName}_id",
                    'code'        => 'id',
                    'name'       => 'ID',
                    'type'       => 'varchar',
                    'required'   => false,
                    'readOnly'   => true,
                    'entityId'   => $entityName,
                    'entityName' => $this->translate($entityName, 'scopeNames')
                ];
            }

            foreach ($this->getMetadata()->get(['entityDefs', $entityName, 'fields'], []) as $fieldName => $fieldDefs) {
                if (is_array($types) && !in_array($fieldDefs['type'], $types)) {
                    continue;
                }

                if (!empty($fieldDefs['multilangField'])) {
                    continue;
                }

                if ($filterIsMultilang && empty($fieldDefs['isMultilang'])) {
                    continue;
                }

                if (!$allowHidden && !empty($fieldDefs['emHidden'])) {
                    continue;
                }

                if ($filterExportDisabled && (!empty($fieldDefs['exportDisabled']) || !empty($fieldDefs['combinedField']) || !empty($fieldDefs['unitIdField']))) {
                    continue;
                }

                if ($filterMassUpdateDisabled && (!empty($fieldDefs['massUpdateDisabled']) || !empty($fieldDefs['layoutMassUpdateDisabled']))) {
                    continue;
                }

                if (!empty($item = $this->prepareItem($entityName, $fieldName, $fieldDefs, $allowHidden))) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    public function validateCode(OrmEntity $entity): void
    {
    }

    public function validateUnique(OrmEntity $entity): void
    {
    }

    protected function beforeSave(OrmEntity $entity, array $options = [])
    {
        parent::beforeSave($entity, $options);

        $this->validateDefaultValue($entity);
        $this->validateModifiedExtended($entity);

        if ($this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.links.{$entity->get('code')}.type") === 'hasOne') {
            $entity->set('isMultilang', $entity->getFetched('isMultilang'));
        }

        if (!empty($entity->get('pattern')) && ($entity->isNew() || $entity->isAttributeChanged('pattern'))) {
            if (!RegexUtil::validate($entity->get('pattern'))) {
                throw new BadRequest(
                    sprintf($this->getLanguage()->translate('regexSyntaxError', 'exceptions', 'FieldManager'), 'pattern')
                );
            }
        }

        if ($this->getMetadata()->get("scopes.{$entity->get('entityId')}.hasAttribute")) {
            $attribute = $this->getEntityManager()->getRepository('Attribute')
                ->where([
                    'entityId'   => $entity->get('entityId'),
                    'systemName' => $entity->get('code')
                ])
                ->findOne();

            if (!empty($attribute)) {
                throw new BadRequest("Attribute with such code exists for the {$entity->get('entityId')}.");
            }
        }

        if ($this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.fields.{$entity->get('code')}.multilangField")) {
            throw new Forbidden();
        }

        $primaryEntityId = $this->getMetadata()->get("scopes.{$entity->get('entityId')}.primaryEntityId");
        if (!empty($primaryEntityId) &&
            !empty($this->getMetadata()->get("entityDefs.$primaryEntityId.fields.{$entity->get('code')}.type"))) {
            throw new Forbidden("You cannot modify properties of the primary entity.");
        }

        if (!empty($entity->get('foreignEntityId'))) {
            if ($this->getMetadata()->get("scopes.{$entity->get('foreignEntityId')}.primaryEntityId")) {
                throw new Forbidden();
            }
        }

        if ($this->getMetadata()->get("scopes.{$entity->get('entityId')}.type") === 'ReferenceData') {
            if (in_array($entity->get('type'), ['link', 'script', 'autoincrement'])) {
                throw new BadRequest("A field of this type cannot be added to an entity of type Reference.");
            }
        }

        if ($entity->get('type') == 'linkMultiple') {
            if (
                ($this->getMetadata()->get("scopes.{$entity->get('entityId')}.type") === 'ReferenceData' && $entity->isNew())
                || $this->getMetadata()->get("scopes.{$entity->get('foreignEntityId')}.type") === 'ReferenceData'
            ) {
                throw new BadRequest("It is not possible to create a relationship with an entity of type 'ReferenceData'.");
            }

            if ($this->getMetadata()->get("scopes.{$entity->get('foreignEntityId')}.primaryEntityId")) {
                throw new BadRequest("It is not possible to create a relationship with a Derivative Entity.");
            }
        }

        if (!$entity->isNew() && $entity->get('type') === 'bool' && empty($entity->get('allowNullForBool')) && $entity->isAttributeChanged('allowNullForBool')) {
            $connection = $this->getEntityManager()->getConnection();
            $entityName = $entity->get('entityId');
            $type       = $this->getMetadata()->get("scopes.{$entityName}.type");

            if (!empty($type) && $type !== 'ReferenceData') {
                $tableName = $this->getEntityManager()->getMapper()->toDb($entityName);
                $column    = $this->getEntityManager()->getMapper()->toDb($entity->get('code'));
                $connection->createQueryBuilder()
                    ->update($connection->quoteIdentifier($tableName))
                    ->set($column, ':false')
                    ->where("$column is null")
                    ->setParameter('false', false, ParameterType::BOOLEAN)
                    ->executeStatement();
            }
        }

        if (!$entity->isNew() && !empty($entity->get('unique')) && $entity->isAttributeChanged('unique')) {
            $entityName = $entity->get('entityId');
            $type       = $this->getMetadata()->get("scopes.{$entityName}.type");

            if (!empty($type) && $type !== 'ReferenceData') {
                $connection = $this->getEntityManager()->getConnection();
                $tableName  = $connection->quoteIdentifier($this->getEntityManager()->getMapper()->toDb($entityName));
                $column     = $connection->quoteIdentifier($this->getEntityManager()->getMapper()->toDb($entity->get('code')));

                $groupBy = $type === 'Subtype' ? [$column] : [$column, 'deleted'];

                $values = $this->getEntityManager()->getConnection()->createQueryBuilder()
                    ->select(...$groupBy)
                    ->from($tableName)
                    ->groupBy(...$groupBy)
                    ->having("count($column) > 1")
                    ->fetchFirstColumn();

                if (!empty($values)) {
                    $str = join(', ', array_slice($values, 0, 15));
                    if (count($values) > 15) {
                        $str .= ', ...' . (count($values) - 15) . ' more';
                    }

                    throw new BadRequest("You have duplicate unique values in the database for the field '{$entity->get('code')}': <br> $str");
                }
            }
        }

        if (!empty($entity->get('isSlug')) && ($entity->isNew() || $entity->isAttributeChanged('isSlug'))) {
            $entityName = $entity->get('entityId');

            if (!in_array($entity->get('type'), ['varchar', 'int', 'autoincrement'])) {
                throw new BadRequest($this->getLanguage()->translate('invalidSlugFieldType', 'exceptions', 'EntityField'));
            }

            if (empty($entity->get('unique')) && $entity->get('type') !== 'autoincrement') {
                throw new BadRequest($this->getLanguage()->translate('slugFieldMustBeUnique', 'exceptions', 'EntityField'));
            }

            foreach ($this->getMetadata()->get("entityDefs.$entityName.fields", []) as $fieldCode => $fieldDefs) {
                if ($fieldCode !== $entity->get('code') && !empty($fieldDefs['isSlug'])) {
                    throw new BadRequest(sprintf(
                        $this->getLanguage()->translate('onlyOneSlugFieldAllowed', 'exceptions', 'EntityField'),
                        $fieldCode
                    ));
                }
            }
        }

        if (
            !$entity->isNew() && !empty($entity->get('isSlug')) && $entity->get('type') !== 'autoincrement'
            && $entity->isAttributeChanged('unique') && empty($entity->get('unique'))
        ) {
            $entity->set('isSlug', false);
        }

        if (!empty($entity->get('required') && $entity->isAttributeChanged('required'))) {
            $entityName = $entity->get('entityId');
            $type       = $this->getMetadata()->get("scopes.{$entityName}.type");
            $fieldType  = $entity->get('type');

            $hasOne = $this->getMetadata()->get("entityDefs.{$entityName}.links.{$entity->get('code')}.type") === 'hasOne';

            if (!empty($type) && $type !== 'ReferenceData' && $fieldType !== 'linkMultiple' && !$hasOne) {
                $connection = $this->getEntityManager()->getDbal();
                $tableName  = $connection->quoteIdentifier($this->getEntityManager()->getMapper()->toDb($entityName));
                $fieldName  = $entity->get('code');

                if ($entity->isNew()) {
                    if (in_array($fieldType, ['rangeInt', 'rangeFloat'])) {
                        $hasDefault = !empty($entity->get('defaultFrom')) || !empty($entity->get('defaultTo'));
                    } elseif ($fieldType === 'bool') {
                        $hasDefault = $entity->get('default') !== null;
                    } else {
                        $hasDefault = !empty($entity->get('default'));
                    }

                    if (!empty($entity->get('measureId'))) {
                        $hasDefault = $hasDefault && !empty($entity->get('defaultUnit'));
                    }

                    if (!$hasDefault) {
                        $res = $this->createExistingRecordsQuery($entityName)->fetchOne();

                        if (!empty($res)) {
                            throw new BadRequest($this->getLanguage()->translate('cannotAddRequiredFieldWithExistingRecords', 'exceptions', 'EntityField'));
                        }
                    }
                } else {
                    $conditions = [];

                    if (in_array($fieldType, ['rangeInt', 'rangeFloat'])) {
                        $fromColumn = $connection->quoteIdentifier($this->getEntityManager()->getMapper()->toDb($fieldName . 'From'));
                        $toColumn   = $connection->quoteIdentifier($this->getEntityManager()->getMapper()->toDb($fieldName . 'To'));

                        $conditions[] = '(' . $fromColumn . ' IS NULL AND ' . $toColumn . ' IS NULL)';
                    } else {
                        if (in_array($fieldType, ['file', 'link'])) {
                            $fieldName .= 'Id';
                        }
                        $column = $connection->quoteIdentifier($this->getEntityManager()->getMapper()->toDb($fieldName));
                        if (in_array($fieldType, ['int', 'float', 'bool', 'date', 'datetime'])) {
                            $conditions[] = $column . ' IS NULL';
                        } else {
                            $conditions[] = '(' . $column . ' IS NULL OR ' . $column . ' = :empty)';
                        }
                    }

                    if (!empty($entity->get('measureId')) && in_array($fieldType, ['int', 'float', 'varchar', 'rangeInt', 'rangeFloat'])) {
                        $unitColumn   = $connection->quoteIdentifier($this->getEntityManager()->getMapper()->toDb($fieldName . 'UnitId'));
                        $conditions[] = '(' . $unitColumn . ' IS NULL OR ' . $unitColumn . ' = :empty)';
                    }

                    $qb = $this->createExistingRecordsQuery($entityName)
                        ->andWhere(implode(' OR ', $conditions))
                        ->setParameter('empty', '');

                    if ($entity->get('entityId') == 'User') {
                        $qb
                            ->andWhere('type = :type')
                            ->setParameter('type', PasswordAuthentication::USER_TYPE);
                    }

                    $res = $qb->fetchOne();

                    if (!empty($res)) {
                        throw new BadRequest($this->getLanguage()->translate('nullValuesExist', 'exceptions', 'EntityField'));
                    }
                }
            }
        }

        if (!empty($entity->get('default'))) {
            if ($entity->get('type') === 'varchar' && $entity->get('defaultValueType') !== 'script') {
                $maxLength = $this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.fields.{$entity->get('code')}.len", 255);

                if (strlen($entity->get('default')) > $maxLength) {
                    throw new BadRequest("Default value is to long. Maximum length is {$maxLength}.");
                }
            }

        }

        if ($entity->isNew() || $entity->isAttributeChanged('options')) {
            $optionCodes = $entity->get('options') ?? [];
            if (count($optionCodes) !== count(array_unique($optionCodes))) {
                throw new BadRequest(
                    $this->getLanguage()->translate('optionCodeShouldBeUnique', 'exceptions', 'EntityField')
                );
            }
        }

        if (!$entity->isNew() && $entity->isAttributeChanged('options')) {
            $newOptions     = $entity->get('options') ?? [];
            $deletedOptions = array_values(array_diff($entity->getFetched('options') ?? [], $newOptions));

            foreach ($this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.fields.{$entity->get('code')}.conditionalProperties.disableOptions") ?? [] as $row) {
                if (empty($row['options']) || !is_array($row['options'])) {
                    continue;
                }

                foreach ($deletedOptions as $deletedOption) {
                    if (in_array($deletedOption, $row['options'])) {
                        throw new BadRequest(sprintf(
                            $this->getLanguage()->translate('optionCodeUsedInDisabledOptionsRulesDelete', 'exceptions', 'EntityField'),
                            $deletedOption
                        ));
                    }
                }
            }

            if (!empty($deletedOptions) && empty($options['skipOptionsUsageCheck'])) {
                $tableName = $this->getEntityManager()->getMapper()->toDb($entity->get('entityId'));
                $column = $this->getEntityManager()->getMapper()->toDb($entity->get('code'));

                $query = $this->createExistingRecordsQuery($entity->get('entityId'));

                $conditions = [$query->expr()->in($column, ':options')];
                $query->setParameter('options', $deletedOptions, Mapper::getParameterType($deletedOptions));

                foreach ($deletedOptions as $i => $deletedOption) {
                    $conditions[] = $query->expr()->like($column, ":option$i");
                    $query->setParameter("option$i", "%\"$deletedOption\"%");
                }

                $query->andWhere($query->expr()->or(...$conditions));

                if (!empty($query->fetchOne())) {
                    throw new BadRequest($this->getLanguage()->translate('listOptionCannotBeDeleted', 'exceptions'));
                }
            }
        }
    }

    protected function afterSave(OrmEntity $entity, array $options = [])
    {
        $this->updateEntityFromVirtualFields($entity);
        parent::afterSave($entity, $options);
        $this->clearEntityScriptFields($entity);
    }

    public function updateOptionCode(string $id, string $oldValue, string $newValue): bool
    {
        $fieldEntity = $this->get($id);
        if (empty($fieldEntity)) {
            throw new NotFound();
        }

        $scope = $fieldEntity->get('entityId');
        $field = $fieldEntity->get('code');
        $type  = $this->getMetadata()->get("scopes.{$scope}.type");

        if (!in_array($oldValue, $fieldEntity->get('options'))) {
            throw new BadRequest('Such option old option code does not exist.');
        }

        if (in_array($newValue, $fieldEntity->get('options'))) {
            throw new BadRequest('Such new option code already exists');
        }

        foreach ($this->getMetadata()->get("entityDefs.{$scope}.fields.{$field}.conditionalProperties.disableOptions") ?? [] as $row) {
            if (empty($row['options']) || !is_array($row['options']) || !in_array($oldValue, $row['options'])) {
                continue;
            }

            throw new BadRequest(sprintf(
                $this->getLanguage()->translate('optionCodeUsedInDisabledOptionsRules', 'exceptions', 'EntityField'),
                $oldValue
            ));
        }

        // update options metadata
        $options       = $fieldEntity->get('options');
        $key           = array_search($oldValue, $options);
        $options[$key] = $newValue;
        $fieldEntity->set('options', $options);
        if ($fieldEntity->get('default') === $oldValue) {
            $fieldEntity->set('default', $newValue);
        }
        $this->save($fieldEntity, ['skipOptionsUsageCheck' => true]);

        // replace Translations
        $translationRepository = $this->getEntityManager()->getRepository('Translation');
        $label = $translationRepository->getOptionTranslation($scope, $field, $oldValue);
        if (!empty($label)) {
            $newLabel = $translationRepository->getOptionTranslation($scope, $field, $newValue);
            if (empty($newLabel)) {
                $newLabel = $translationRepository->get();
            }

            foreach ($label->entityDefs['fields'] as $name => $defs) {
                if (!empty($defs['isValue'])) {
                    $newLabel->set($name, $label->get($name));
                }
            }
            $newLabel->set('customizedLanguages', $label->get('customizedLanguages'));
            $newLabel->set(['module' => 'custom', 'code' => "$scope.options.$field.$newValue"]);

            if ($label->get('module') === 'custom') {
                $translationRepository->deleteTranslationOption($scope, $field, $oldValue);
            }

            $this->getEntityManager()->saveEntity($newLabel);
        }

        // replace values in database
        if ($type === 'ReferenceData') {
            $file = ReferenceData::DIR_PATH . DIRECTORY_SEPARATOR . $scope . '.json';
            if (file_exists($file)) {
                $data         = json_decode(file_get_contents($file), true);
                $shouldUpdate = false;
                foreach ($data as $code => $item) {
                    if (empty($item[$field])) {
                        continue;
                    }

                    if ($fieldEntity->get('type') === 'enum' && $item[$field] === $oldValue) {
                        $data[$code][$field] = $item[$field] = $newValue;
                        $shouldUpdate        = true;
                    }

                    if ($fieldEntity->get('type') === 'multiEnum' && in_array($oldValue, $values = $item[$field] ?? [])) {
                        $key = array_search($oldValue, $values);
                        if ($key !== false) {
                            $values[$key]        = $newValue;
                            $data[$code][$field] = $item[$field] = $values;
                            $shouldUpdate        = true;
                        }
                    }
                }
                if ($shouldUpdate) {
                    file_put_contents($file, json_encode($data));
                }
            }
        } else {
            $connection = $this->getEntityManager()->getConnection();
            $tableName  = $this->getEntityManager()->getMapper()->toDb($scope);
            $column     = $this->getEntityManager()->getMapper()->toDb($field);

            if ($fieldEntity->get('type') === 'enum') {
                $connection->createQueryBuilder()
                    ->update($connection->quoteIdentifier($tableName))
                    ->set($column, ':newValue')
                    ->where("$column = :oldValue")
                    ->setParameter('newValue', $newValue)
                    ->setParameter('oldValue', $oldValue)
                    ->executeStatement();
            } else {
                $connection->createQueryBuilder()
                    ->update($connection->quoteIdentifier($tableName))
                    ->set($column, "REPLACE($column, :oldValue, :newValue)")
                    ->where("$column LIKE :oldValueWildcard")
                    ->setParameter('newValue', '"' . $newValue . '"')
                    ->setParameter('oldValue', '"' . $oldValue . '"')
                    ->setParameter('oldValueWildcard', '%' . '"' . $oldValue . '"' . '%')
                    ->executeStatement();
            }
        }

        return true;
    }

    protected function beforeRemove(OrmEntity $entity, array $options = [])
    {
        if (
            $this->getMetadata()->get("scopes.{$entity->get('entityId')}.customizable") === false
            || $this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.fields.{$entity->get('code')}.customizable") === false
        ) {
            throw new Forbidden();
        }

        $primaryEntityId = $this->getMetadata()->get("scopes.{$entity->get('entityId')}.primaryEntityId");
        if (
            empty($entity->get('isCustom'))
            || (!empty($primaryEntityId) && !empty($this->getMetadata()->get("entityDefs.$primaryEntityId.fields.{$entity->get('code')}.type")))
        ) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('notCustomFieldCannotBeDeleted', 'exceptions', 'EntityField'), $entity->get('code')));
        }

        $this->validateFieldIsNotUsedInUniqueIndex((string)$entity->get('entityId'), (string)$entity->get('code'));

        if (!empty($entity->get('foreignEntityId')) && !empty($entity->get('foreignCode'))) {
            $this->validateFieldIsNotUsedInUniqueIndex((string)$entity->get('foreignEntityId'), (string)$entity->get('foreignCode'));
        }

        parent::beforeRemove($entity, $options);
    }

    protected function createExistingRecordsQuery(string $entityName): QueryBuilder
    {
        $dbal   = $this->getEntityManager()->getDbal();
        $mapper = $this->getEntityManager()->getMapper();
        $table  = $dbal->quoteIdentifier($mapper->toDb($entityName));

        $query = $dbal->createQueryBuilder();

        if ($this->getMetadata()->get(['scopes', $entityName, 'type']) === 'Subtype') {
            $supertype = $this->getMetadata()->get(['scopes', $entityName, 'supertypeId']);
            $query
                ->select('t.id')
                ->from($table, 't')
                ->innerJoin('t', $dbal->quoteIdentifier($mapper->toDb($supertype)), 's', 's.id = t.id')
                ->where('s.deleted = :false');
        } else {
            $query
                ->select('id')
                ->from($table)
                ->where('deleted = :false');
        }

        return $query->setParameter('false', false, ParameterType::BOOLEAN);
    }

    protected function validateFieldIsNotUsedInUniqueIndex(string $entityName, string $field): void
    {
        if (empty($entityName) || empty($field)) {
            return;
        }

        $indexes = $this->getEntityManager()->getRepository('EntityUniqueIndex')->findIndexesByField($entityName, $field);
        if (empty($indexes)) {
            return;
        }

        throw new BadRequest(sprintf(
            $this->getLanguage()->translate('fieldIsUsedInUniqueIndex', 'exceptions', 'EntityField'),
            $this->translate($field, 'fields', $entityName),
            implode(', ', $indexes)
        ));
    }

    public function insertEntity(OrmEntity $entity): bool
    {
        if (!preg_match('/^[a-z]([a-zA-Z0-9_]*[a-zA-Z0-9])?$/', $entity->get('code'))) {
            throw new BadRequest("System Name is invalid.");
        }

        if ($this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.fields.{$entity->get('code')}")) {
            throw new Conflict("Entity field '{$entity->get('code')}' is already exists.");
        }

        if (in_array($entity->get('type'), ['link', 'linkMultiple']) && $this->isWithoutForeignField($entity)) {
            $entity->set('foreignCode', null);
        }

        if (in_array($entity->get('type'), ['link', 'linkMultiple'])) {
            if (!$this->isWithoutForeignField($entity) && (
                empty($entity->get('foreignCode'))
                || !preg_match('/^[a-z]([a-zA-Z0-9_]*[a-zA-Z0-9])?$/', $entity->get('foreignCode'))
            )) {
                throw new BadRequest($this->getLanguage()->translate('foreignCodeIsInvalid', 'exceptions', 'EntityField'));
            }

            if (!empty($entity->get('foreignCode')) && $this->getMetadata()->get("entityDefs.{$entity->get('foreignEntityId')}.fields.{$entity->get('foreignCode')}")) {
                throw new Conflict("Entity field '{$entity->get('foreignCode')}' is already exists.");
            }

            if ($entity->get('type') === 'linkMultiple' && $entity->get('relationType') === 'manyToMany') {
                if (
                    empty($entity->get('relationName'))
                    || !preg_match('/^[A-Z][A-Za-z0-9]*$/', $entity->get('relationName'))
                ) {
                    throw new BadRequest($this->getLanguage()->translate('relationNameIsInvalid', 'exceptions', 'EntityField'));
                }

                if ($this->getMetadata()->get(['scopes', $entity->get('relationName')])) {
                    throw new BadRequest(sprintf($this->getLanguage()->translate('relationAlreadyUsed', 'exceptions', 'EntityField'), $entity->get('relationName')));
                }
            }
        }

        $this->validateSubtypeNames($entity->get('entityId'), $entity->get('code'), $entity->get('type'), !empty($entity->get('isMultilang')));

        if (in_array($entity->get('type'), ['link', 'linkMultiple']) && !empty($entity->get('foreignEntityId')) && !empty($entity->get('foreignCode'))) {
            $foreignType = $entity->get('type') === 'link' && $entity->get('relationType') === 'oneToOne' ? 'link' : 'linkMultiple';
            $this->validateSubtypeNames($entity->get('foreignEntityId'), $entity->get('foreignCode'), $foreignType, $entity->get('type') === 'link' && !empty($entity->get('isMultilang')));
        }

        $this->validateColumnNames($entity);

        $entity->id = "{$entity->get('entityId')}_{$entity->get('code')}";
        $entity->set('isCustom', true);

        // update metadata
        $this->updateField($entity, []);

        return true;
    }

    protected function validateColumnNames(OrmEntity $entity): void
    {
        $code = $entity->get('code');
        $type = $entity->get('type');

        $this->validateColumnNamesLength($entity->get('entityId'), $this->getStoredFieldNames($entity));

        if ($entity->isNew() && $type === 'linkMultiple' && $entity->get('relationType') !== 'manyToMany' && !empty($entity->get('foreignCode'))) {
            $this->validateColumnNamesLength($entity->get('foreignEntityId'), [$entity->get('foreignCode') . 'Id']);
        }

        if ($entity->isNew() && $type === 'linkMultiple' && !empty($entity->get('dragDropSorting'))) {
            $relationName = $entity->get('relationType') === 'manyToMany' ? $entity->get('relationName') : null;
            $this->validateColumnNamesLength(
                !empty($relationName) ? ucfirst($relationName) : $entity->get('foreignEntityId'),
                [$this->getDragDropSortField($entity->get('entityId'), $code, ['relationName' => $relationName])]
            );
        }
    }

    protected function validateColumnNamesLength(string $entityName, array $fields): void
    {
        if ($this->getMetadata()->get(['scopes', $entityName, 'type']) === 'ReferenceData') {
            return;
        }

        foreach ($fields as $field) {
            $column = Util::toUnderScore($field);
            if (strlen($column) > QueryConverter::MAX_IDENTIFIER_LENGTH) {
                throw new BadRequest(sprintf(
                    $this->getLanguage()->translate('columnNameIsTooLong', 'exceptions', 'EntityField'),
                    $column,
                    strlen($column),
                    QueryConverter::MAX_IDENTIFIER_LENGTH
                ));
            }
        }
    }

    protected function getStoredFieldNames(OrmEntity $entity): array
    {
        $code = $entity->get('code');
        $type = $entity->get('type');

        if (in_array($type, ['linkMultiple', 'foreign'], true)) {
            return [];
        }

        $storedFields = array_filter(
            in_array($type, ['rangeInt', 'rangeFloat'], true) ? [$code . 'From', $code . 'To'] : [$code],
            fn(string $field) => empty($this->getMetadata()->get(['entityDefs', $entity->get('entityId'), 'fields', $field, 'notStorable']))
        );

        if (empty($storedFields)) {
            return [];
        }

        $isMultilang = !empty($entity->get('isMultilang')) && !empty($this->getMetadata()->get(['fields', $type, 'multilingual']));
        $hasUnit     = !empty($entity->get('measureId')) && in_array($type, ['int', 'float', 'rangeInt', 'rangeFloat', 'varchar'], true);
        $hasPrefix   = !empty($entity->get('prefixEnabled')) && in_array($type, ['int', 'float', 'varchar'], true);

        $names = $isMultilang ? $this->getLanguageFieldNames($code) : [$code];

        $result = [];
        foreach ($names as $name) {
            switch ($type) {
                case 'link':
                case 'file':
                    $result[] = $name . 'Id';
                    break;
                case 'linkParent':
                    $result[] = $name . 'Id';
                    $result[] = $name . 'Type';
                    break;
                case 'rangeInt':
                case 'rangeFloat':
                    array_push($result, ...array_values($storedFields));
                    break;
                default:
                    $result[] = $name;
            }

            if ($hasUnit) {
                $result[] = $name . 'UnitId';
            }

            if ($hasPrefix) {
                $result[] = $name . 'PrefixId';
            }
        }

        return $result;
    }

    public function isWithoutForeignField(OrmEntity $entity): bool
    {
        $relationType = self::RELATION_TYPES_WITHOUT_FOREIGN_FIELD[$entity->get('type')] ?? null;

        return !empty($entity->get('withoutForeignField'))
            && !empty($relationType)
            && $this->getMetadata()->get(['scopes', $entity->get('foreignEntityId'), 'type']) !== 'ReferenceData'
            && ($entity->get('relationType') ?? 'manyToOne') === $relationType;
    }

    protected function createLinkWithoutForeignField(OrmEntity $entity): void
    {
        if ($entity->get('type') === 'link') {
            $linkDefs = [
                'type'         => 'belongsTo',
                'relationType' => 'manyToOne',
                'entity'       => $entity->get('foreignEntityId'),
            ];
        } else {
            $linkDefs = [
                'type'         => 'hasMany',
                'relationName' => $entity->get('relationName'),
                'entity'       => $entity->get('foreignEntityId'),
            ];
        }

        $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
            'links' => [
                $entity->get('code') => $linkDefs
            ]
        ]);
    }

    protected function validateSubtypeNames(string $entityName, string $field, string $type, bool $isMultilang): void
    {
        /** @var Entity $entityRepository */
        $entityRepository = $this->getEntityManager()->getRepository('Entity');

        $subtypes = $entityRepository->getSubtypesIds($entityName);
        $supertype = $this->getMetadata()->get(['scopes', $entityName, 'type']) === 'Subtype'
            ? $this->getMetadata()->get(['scopes', $entityName, 'supertypeId'])
            : null;

        if (empty($subtypes) && empty($supertype)) {
            return;
        }

        $names = $this->getDerivedNames($field, $type, $isMultilang);

        if (!empty($subtypes)) {
            foreach (Entity::SUBTYPE_RESERVED_FIELDS as $reserved) {
                if (in_array($reserved, $names, true)) {
                    throw new BadRequest(sprintf($this->getLanguage()->translate('subtypeFieldIsReserved', 'exceptions', 'EntityField'), $reserved));
                }
            }
        }

        $related = [];
        if (!empty($supertype)) {
            $related[$supertype] = 'fieldNameConflictsWithSupertype';
        }
        foreach ($subtypes as $subtype) {
            $related[$subtype] = 'fieldNameConflictsWithSubtype';
        }

        foreach ($related as $relatedEntity => $label) {
            $occupied = [];
            foreach ($this->getMetadata()->get(['entityDefs', $relatedEntity, 'fields'], []) as $relatedField => $defs) {
                if (in_array($relatedField, ['id', '_meta', 'supertype'], true)) {
                    continue;
                }
                $occupied = array_merge($occupied, $this->getDerivedNames($relatedField, $defs['type'] ?? '', false));
            }

            $conflicts = array_values(array_intersect($names, $occupied));
            if (!empty($conflicts)) {
                throw new BadRequest(sprintf(
                    $this->getLanguage()->translate($label, 'exceptions', 'EntityField'),
                    $conflicts[0],
                    $this->translate($relatedEntity, 'scopeNames')
                ));
            }
        }
    }

    protected function getDerivedNames(string $field, string $type, bool $isMultilang): array
    {
        $names = [];
        foreach ($isMultilang ? $this->getLanguageFieldNames($field) : [$field] as $name) {
            $names[] = $name;

            if ($type === 'link') {
                $names[] = $name . 'Id';
                $names[] = $name . 'Name';
            } elseif ($type === 'linkMultiple') {
                $names[] = $name . 'Ids';
                $names[] = $name . 'Names';
            }
        }

        return $names;
    }

    protected function getLanguageFieldNames(string $field): array
    {
        $names = [$field];
        foreach ($this->getConfig()->get('inputLanguageList', []) as $locale) {
            $names[] = $field . ucfirst(Util::toCamelCase(strtolower($locale)));
        }

        return $names;
    }

    public function updateEntity(OrmEntity $entity): bool
    {
        if ($entity->isAttributeChanged('code')) {
            throw new BadRequest("Code cannot be changed.");
        }

        if ($entity->isAttributeChanged('foreignCode')) {
            throw new BadRequest("Foreign Code cannot be changed.");
        }

        if ($entity->isAttributeChanged('type')) {
            throw new BadRequest("Type cannot be changed.");
        }

        if ($entity->isAttributeChanged('entityId')) {
            throw new BadRequest("Entity cannot be changed.");
        }

        if ($entity->isAttributeChanged('foreignEntityId')) {
            throw new BadRequest("Foreign Entity cannot be changed.");
        }

        if (!empty($entity->get('withoutForeignField')) !== !empty($entity->getFetched('withoutForeignField'))) {
            throw new BadRequest("Without Foreign Field cannot be changed.");
        }

        if ($entity->isAttributeChanged('relationName')) {
            throw new BadRequest("Middle Table Name cannot be changed.");
        }

        foreach (['isMultilang', 'measureId', 'prefixEnabled'] as $param) {
            if ($entity->isAttributeChanged($param) && !empty($entity->get($param))) {
                $this->validateColumnNames($entity);
                break;
            }
        }

        $loadedData = $this->getMetadata()->loadData();

        $this->updateField($entity, $loadedData);

        return true;
    }

    protected function updateField(OrmEntity $entity, array $loadedData): void
    {
        $saveMetadata = $entity->isNew();

        if ($entity->isNew()) {
            if ($this->isWithoutForeignField($entity)) {
                $this->createLinkWithoutForeignField($entity);
            } elseif ($entity->get('type') === 'link') {
                $foreignType = $this->getMetadata()->get(['scopes', $entity->get('foreignEntityId'), 'type']);

                if ($foreignType !== 'ReferenceData') {
                    $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                        'links' => [
                            $entity->get('code') => [
                                'type'         => 'belongsTo',
                                'relationType' => $entity->get('relationType') ?? 'manyToOne',
                                'foreign'      => $entity->get('foreignCode'),
                                'entity'       => $entity->get('foreignEntityId'),
                            ]
                        ]
                    ]);

                    if ($entity->get('relationType') === 'oneToOne') {
                        $this->getMetadata()->set('entityDefs', $entity->get('foreignEntityId'), [
                            'fields' => [
                                $entity->get('foreignCode') => [
                                    'type'     => 'link',
                                    'isCustom' => true
                                ]
                            ]
                        ]);
                        $this->getMetadata()->set('entityDefs', $entity->get('foreignEntityId'), [
                            'links' => [
                                $entity->get('foreignCode') => [
                                    'type'    => 'hasOne',
                                    'foreign' => $entity->get('code'),
                                    'entity'  => $entity->get('entityId'),
                                ]
                            ]
                        ]);
                    } else {
                        $this->getMetadata()->set('entityDefs', $entity->get('foreignEntityId'), [
                            'fields' => [
                                $entity->get('foreignCode') => [
                                    'type'                 => 'linkMultiple',
                                    'noLoad'               => true,
                                    'layoutDetailDisabled' => true,
                                    'massUpdateDisabled'   => true,
                                    'isCustom'             => true
                                ]
                            ]
                        ]);
                        $this->getMetadata()->set('entityDefs', $entity->get('foreignEntityId'), [
                            'links' => [
                                $entity->get('foreignCode') => [
                                    'type'    => 'hasMany',
                                    'foreign' => $entity->get('code'),
                                    'entity'  => $entity->get('entityId'),
                                ]
                            ]
                        ]);
                    }
                } else {
                    $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                        'fields' => [
                            $entity->get('code') => [
                                'entity' => $entity->get('foreignEntityId'),
                            ]
                        ]
                    ]);
                }
            } elseif ($entity->get('type') === 'linkMultiple') {
                if ($entity->get('relationType') === 'manyToMany') {
                    $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                        'links' => [
                            $entity->get('code') => [
                                'type'         => 'hasMany',
                                'foreign'      => $entity->get('foreignCode'),
                                'relationName' => $entity->get('relationName'),
                                'entity'       => $entity->get('foreignEntityId'),
                            ]
                        ]
                    ]);

                    $this->getMetadata()->set('entityDefs', $entity->get('foreignEntityId'), [
                        'fields' => [
                            $entity->get('foreignCode') => [
                                'type'                 => 'linkMultiple',
                                'noLoad'               => true,
                                'layoutDetailDisabled' => true,
                                'massUpdateDisabled'   => true,
                                'isCustom'             => true
                            ]
                        ]
                    ]);
                    $this->getMetadata()->set('entityDefs', $entity->get('foreignEntityId'), [
                        'links' => [
                            $entity->get('foreignCode') => [
                                'type'         => 'hasMany',
                                'foreign'      => $entity->get('code'),
                                'relationName' => $entity->get('relationName'),
                                'entity'       => $entity->get('entityId'),
                            ]
                        ]
                    ]);
                } else {
                    $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                        'links' => [
                            $entity->get('code') => [
                                'type'    => 'hasMany',
                                'foreign' => $entity->get('foreignCode'),
                                'entity'  => $entity->get('foreignEntityId'),
                            ]
                        ]
                    ]);

                    $this->getMetadata()->set('entityDefs', $entity->get('foreignEntityId'), [
                        'fields' => [
                            $entity->get('foreignCode') => [
                                'type' => 'link'
                            ]
                        ]
                    ]);
                    $this->getMetadata()->set('entityDefs', $entity->get('foreignEntityId'), [
                        'links' => [
                            $entity->get('foreignCode') => [
                                'type'    => 'belongsTo',
                                'foreign' => $entity->get('code'),
                                'entity'  => $entity->get('entityId'),
                            ]
                        ]
                    ]);
                }
            }
        }

        $subtype    = $this->getMetadata()->getSubtypeScope('EntityField', (string)$entity->get('type'));
        $defsScope  = $subtype ?? $this->entityName;
        $typeFields = $this->getParamFields($subtype);

        if ($entity->get('defaultValueType') === 'script' && $entity->isAttributeChanged('defaultScript')) {
            $entity->set('default', $entity->get('defaultScript'));
        }

        foreach (array_merge(['where'], $typeFields) as $field) {
            if ($this->getMetadata()->get(['entityDefs', $defsScope, 'fields', $field, 'notStorable'])) {
                continue;
            }

            $fieldType = $this->getMetadata()->get(['entityDefs', $defsScope, 'fields', $field, 'type']);

            $key = $field;
            if ($fieldType === 'link') {
                $field .= 'Id';
                $key = in_array($key, self::LINK_PARAMS_STORED_BY_NAME, true) ? $key : $field;
            } elseif ($fieldType === 'linkMultiple') {
                $field .= 'Ids';
            }

            $loadedVal = $loadedData['entityDefs'][$entity->get('entityId')]['fields'][$entity->get('code')][$key] ?? null;

            if ($field === 'where' && isset($entity->_input->data)) {
                $value = !empty($where = $entity->_input->data?->where) ? json_decode(json_encode($where), true) : [];
                if ($loadedVal !== $value) {
                    $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                        'fields' => [
                            $entity->get('code') => [
                                $field => $value
                            ]
                        ]
                    ]);
                    $saveMetadata = true;
                }
                continue;
            }

            if (!$entity->isAttributeChanged($field)) {
                continue;
            }

            if ($loadedVal === $entity->get($field)) {
                $this->getMetadata()->delete('entityDefs', $entity->get('entityId'), [
                    "fields.{$entity->get('code')}.{$key}"
                ]);
            } else {
                $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                    'fields' => [
                        $entity->get('code') => [
                            $key => $entity->get($field)
                        ]
                    ]
                ]);
            }
            $saveMetadata = true;
        }

        if ($entity->isAttributeChanged('name') && !empty($entity->get('name'))) {
            $this
                ->getTranslationRepository()
                ->setTranslation($entity->get('entityId'), 'fields', $entity->get('code'), $entity->get('name'));
        }

        if ($entity->isAttributeChanged('tooltipText') && !empty($entity->get('tooltipText'))) {
            $this
                ->getTranslationRepository()
                ->setTranslation($entity->get('entityId'), 'tooltips', $entity->get('code'), $entity->get('tooltipText'));
        }

        if ($entity->get('type') === 'linkMultiple' && $entity->isAttributeChanged('linkMultipleField')) {
            $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                'fields' => [
                    $entity->get('code') => [
                        'noLoad'               => empty($entity->get('linkMultipleField')),
                        'layoutDetailDisabled' => empty($entity->get('linkMultipleField')),
                        'massUpdateDisabled'   => empty($entity->get('linkMultipleField'))
                    ]
                ]
            ]);
            $saveMetadata = true;
        }

        if ($entity->get('type') === 'linkMultiple' && $entity->isAttributeChanged('dragDropSorting') && $this->updateDragDropSorting($entity)) {
            $saveMetadata = true;
        }

        $conditionalProperties = $this->getMetadata()->get("entityDefs.{$entity->get('entityId')}.fields.{$entity->get('code')}.conditionalProperties") ?? [];

        $conditionalPropertiesChanged = false;
        if ($entity->isAttributeChanged('conditionalRequired')) {
            $conditionalProperties['required'] = $entity->get('conditionalRequired');
            $conditionalPropertiesChanged      = true;
        }

        if ($entity->isAttributeChanged('conditionalRequiredForReadiness')) {
            $conditionalProperties['requiredForReadiness'] = $entity->get('conditionalRequiredForReadiness');
            $conditionalPropertiesChanged                  = true;
        }

        if ($entity->isAttributeChanged('conditionalReadOnly')) {
            $conditionalProperties['readOnly'] = $entity->get('conditionalReadOnly');
            $conditionalPropertiesChanged      = true;
        }

        if ($entity->isAttributeChanged('conditionalProtected')) {
            $conditionalProperties['protected'] = $entity->get('conditionalProtected');
            $conditionalPropertiesChanged       = true;
        }

        if ($entity->isAttributeChanged('conditionalVisible')) {
            $conditionalProperties['visible'] = $entity->get('conditionalVisible');
            $conditionalPropertiesChanged     = true;
        }

        if ($entity->isAttributeChanged('conditionalDisableOptions')) {
            $conditionalProperties['disableOptions'] = $entity->get('conditionalDisableOptions');
            $conditionalPropertiesChanged            = true;
        }

        if ($conditionalPropertiesChanged) {
            foreach ($conditionalProperties as $key => $value) {
                if ($value === null) {
                    unset($conditionalProperties[$key]);
                    $this->getMetadata()->delete('entityDefs', $entity->get('entityId'), [
                        "fields.{$entity->get('code')}.conditionalProperties.$key"
                    ]);
                }
            }

            if (!empty($conditionalProperties)) {
                $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                    'fields' => [
                        $entity->get('code') => [
                            'conditionalProperties' => $conditionalProperties,
                        ],
                    ],
                ]);
            } else {
                $this->getMetadata()->delete('entityDefs', $entity->get('entityId'),
                    ["fields.{$entity->get('code')}.conditionalProperties"]);
            }

            $saveMetadata = true;
        }

        if (($entity->isNew() || $entity->isAttributeChanged('translatedOptions')) && in_array($entity->get('type'), ['enum', 'multiEnum'])) {
            $deletedOptions           = [];
            $updatedOrCreatedOptions  = [];
            $newTranslationOptions    = $entity->get('translatedOptions') ?? new \stdClass();
            $fetchedTranslatedOptions = $entity->getFetched('translatedOptions') ?? new \stdClass();
            $fetchedOptions           = $entity->getFetched('options') ?? [];
            $newOptions               = $entity->get('options') ?? [];
            foreach ($fetchedOptions as $option) {
                if (!in_array($option, $newOptions)) {
                    $deletedOptions[] = $option;
                }

                if (!empty($fetchedTranslatedOptions->{$option}) && !empty($newTranslationOptions->{$option}) && $fetchedTranslatedOptions->{$option} !== $newTranslationOptions->{$option}) {
                    $updatedOrCreatedOptions[] = $option;
                }
            }

            foreach ($newOptions as $option) {
                if (!in_array($option, $fetchedOptions)) {
                    $updatedOrCreatedOptions[] = $option;
                }
            }

            foreach ($deletedOptions as $option) {
                $this
                    ->getTranslationRepository()
                    ->deleteTranslationOption($entity->get('entityId'), $entity->get('code'), $option);
            }

            foreach ($updatedOrCreatedOptions as $option) {
                if (empty($newTranslationOptions->{$option})) {
                    continue;
                }
                $this
                    ->getTranslationRepository()
                    ->setTranslationOption($entity->get('entityId'), $entity->get('code'), $option, $newTranslationOptions->{$option});
            }
        }

        if ($entity->get('type') === 'bool') {
            $notNull = null;
            if ($entity->isNew() && !empty($entity->get('allowNullForBool'))) {
                $notNull = false;
            }

            if (!$entity->isNew() && $entity->isAttributeChanged('allowNullForBool') && !empty($entity->get('allowNullForBool'))) {
                $notNull = false;
            }

            if (!$entity->isNew() && $entity->isAttributeChanged('allowNullForBool') && empty($entity->get('allowNullForBool'))) {
                $notNull = true;
            }

            if ($notNull === false) {
                $this->getMetadata()->set('entityDefs', $entity->get('entityId'), [
                    'fields' => [
                        $entity->get('code') => [
                            'notNull' => false
                        ],
                    ],
                ]);
                $saveMetadata = true;
            } else if ($notNull === true) {
                $this->getMetadata()->delete('entityDefs', $entity->get('entityId'), [
                    "fields.{$entity->get('code')}.notNull"
                ]);
                $saveMetadata = true;
            }
        }

        if ($saveMetadata) {
            $this->getMetadata()->save();
            $this->getDataManager()->rebuild();
        }
    }

    protected function getDragDropSortField(string $entityName, string $link, array $linkDefs): string
    {
        if (!empty($linkDefs['relationName'])) {
            return $link . 'SortOrder';
        }

        return lcfirst($entityName) . ucfirst($link) . 'SortOrder';
    }

    protected function getDragDropSortEntity(array $linkDefs): ?string
    {
        if (($linkDefs['type'] ?? null) !== 'hasMany' || empty($linkDefs['entity'])) {
            return null;
        }

        if (!empty($linkDefs['relationName'])) {
            return ucfirst($linkDefs['relationName']);
        }

        return !empty($linkDefs['foreign']) ? $linkDefs['entity'] : null;
    }

    protected function isDragDropSortingChangeable(string $entityName, string $link, array $linkDefs): bool
    {
        if ($this->getDragDropSortEntity($linkDefs) === null) {
            return false;
        }

        return empty($linkDefs['sortField']) || $linkDefs['sortField'] === $this->getDragDropSortField($entityName, $link, $linkDefs);
    }

    protected function updateDragDropSorting(OrmEntity $entity): bool
    {
        $entityName = (string)$entity->get('entityId');
        $link       = (string)$entity->get('code');
        $linkDefs   = $this->getMetadata()->get(['entityDefs', $entityName, 'links', $link], []);
        $enabled    = !empty($entity->get('dragDropSorting'));

        if ($enabled === !empty($linkDefs['sortField'])) {
            return false;
        }

        if (!$this->isDragDropSortingChangeable($entityName, $link, $linkDefs)) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('dragDropSortingCannotBeChanged', 'exceptions', 'EntityField'), $link));
        }

        $sortEntity = $this->getDragDropSortEntity($linkDefs);
        $sortField  = $this->getDragDropSortField($entityName, $link, $linkDefs);

        if (!$enabled) {
            $this->getMetadata()->delete('entityDefs', $sortEntity, ["fields.$sortField"]);
            $this->getMetadata()->delete('entityDefs', $entityName, ["links.$link.sortField"]);
            $this->getTranslationRepository()->deleteTranslation($sortEntity, 'fields', $sortField);

            return true;
        }

        if (!empty($this->getMetadata()->get(['entityDefs', $sortEntity, 'fields', $sortField]))) {
            throw new BadRequest(sprintf($this->getLanguage()->translate('dragDropSortingFieldIsUsed', 'exceptions', 'EntityField'), $sortField, $sortEntity));
        }

        $this->validateColumnNamesLength($sortEntity, [$sortField]);

        $this->getMetadata()->set('entityDefs', $sortEntity, [
            'fields' => [
                $sortField => [
                    'type'                      => 'int',
                    'relationSortOrder'         => [
                        'entity' => $entityName,
                        'link'   => $link
                    ],
                    'massUpdateDisabled'        => true,
                    'emHidden'                  => true,
                    'isCustom'                  => true
                ]
            ]
        ]);
        $this->getMetadata()->set('entityDefs', $entityName, [
            'links' => [
                $link => [
                    'sortField' => $sortField
                ]
            ]
        ]);

        $this->getTranslationRepository()->setTranslation($sortEntity, 'fields', $sortField, sprintf(
            $this->getLanguage()->translate('dragDropSortField', 'labels', 'EntityField'),
            $this->getLanguage()->translate($entityName, 'scopeNames')
        ));

        return true;
    }

    public function deleteEntity(OrmEntity $entity): bool
    {
        $this->deleteFromMetadata($entity);
        $this->getMetadata()->save();
        $this->getDataManager()->rebuild();

        return true;
    }

    public function deleteFromMetadata(OrmEntity $entity): void
    {
        $scope = $entity->get('entityId');
        $name  = $entity->get('code');

        $linkDefs = $this->getMetadata()->get(['entityDefs', $scope, 'links', $name], []);
        if (!empty($linkDefs['sortField']) && $this->isDragDropSortingChangeable($scope, $name, $linkDefs)) {
            $this->getMetadata()->delete('entityDefs', $this->getDragDropSortEntity($linkDefs), ["fields.{$linkDefs['sortField']}"]);
            $this->getTranslationRepository()->deleteTranslation($this->getDragDropSortEntity($linkDefs), 'fields', $linkDefs['sortField']);
        }

        $foreignScope = $this->getMetadata()->get("entityDefs.$scope.links.$name.entity");
        if (!empty($foreignScope)) {
            $foreign = $this->getMetadata()->get("entityDefs.$scope.links.$name.foreign");
            if (!empty($foreign)) {
                $this->getMetadata()->delete('entityDefs', $foreignScope, ["fields.$foreign", "links.$foreign"]);
            }
        }

        $this->getMetadata()->delete('entityDefs', $scope, ["fields.$name", "links.$name"]);
    }

    public function resetToDefault(OrmEntity $entity): void
    {
        $this->deleteFromMetadata($entity);
        $this->getMetadata()->save();

        foreach (['fields', 'tooltips'] as $category) {
            $this->getTranslationRepository()->resetTranslation($entity->get('entityId'), $category, $entity->get('code'));
        }

        $this->getDataManager()->rebuild();
    }

    public function containsPersonalData(OrmEntity $entity): bool
    {
        if ($this->getMetadata()->get(['scopes', $entity->get('entityId'), 'containsPersonalData'], false)
            && $this->getMetadata()->get(['fields', $entity->get('type'), 'personalData'], false)) {
            return true;
        }

        return false;
    }

    protected function entityHasDerivatives(string $entityName): bool
    {
        if (!isset($this->entitiesHasDerivatives[$entityName])) {
            $this->entitiesHasDerivatives[$entityName] = !empty($this->getEntityManager()->getRepository('Entity')->getDerivativeEntitiesIds($entityName));
        }

        return $this->entitiesHasDerivatives[$entityName];
    }

    protected function validateModifiedExtended(OrmEntity $entity): void
    {
        $entityName = $entity->get('entityId');
        if (
            empty($entity->get('modifiedExtendedEnabled'))
            || !in_array($entity->get('code'), ['parents', 'children'], true)
            || $this->getMetadata()->get(['scopes', $entityName, 'type']) !== 'Hierarchy'
        ) {
            return;
        }

        $other = $entity->get('code') === 'parents' ? 'children' : 'parents';
        if (!empty($this->getMetadata()->get(['entityDefs', $entityName, 'fields', $other, 'modifiedExtendedEnabled']))) {
            throw new BadRequest(str_replace(
                ['{parents}', '{children}'],
                [
                    $this->getLanguage()->translate('parents', 'fields', $entityName),
                    $this->getLanguage()->translate('children', 'fields', $entityName)
                ],
                $this->getLanguage()->translate('parentsAndChildrenShouldNotBothBeModifiedExtended', 'exceptions', 'EntityField')
            ));
        }
    }

    protected function updateEntityFromVirtualFields(OrmEntity $entity): void
    {
        $entityEntity          = $this->getEntityManager()->getEntity('Entity', $entity->get('entityId'));
        $virtualToEntityFields = [
            "isNonComparable"         => "nonComparableFields",
            "isDuplicatableRelation"  => "duplicatableRelations",
        ];

        $needToUpdate = false;
        foreach ($virtualToEntityFields as $field => $entityField) {
            if ($entity->isAttributeChanged($field)) {
                $needToUpdate = true;

                $values = $entityEntity->get($entityField) ?? [];
                if (!empty($entity->get($field))) {
                    if (!in_array($entity->get('code'), $values)) {
                        $values[] = $entity->get('code');
                    }
                } else {
                    $oldValues = $values;
                    $values    = [];
                    foreach ($oldValues as $value) {
                        if ($value === $entity->get('code')) {
                            continue;
                        }
                        $values[] = $value;
                    }
                }

                $entityEntity->set($entityField, $values);
            }
        }

        if ($needToUpdate) {
            $this->getEntityManager()->getRepository('Entity')->save($entityEntity);
        }
    }

    protected function prepareVirtualBoolFields(OrmEntity $entity): void
    {
        $entityEntity          = $this->getEntityManager()->getEntity('Entity', $entity->get('entityId'));
        $virtualToEntityFields = [
            "isNonComparable"         => "nonComparableFields",
            "isDuplicatableRelation"  => "duplicatableRelations",
        ];

        foreach ($virtualToEntityFields as $field => $entityField) {
            $entity->set($field, in_array($entity->get('code'), $entityEntity->get($entityField) ?? []));
        }

        $defaultRelationScopeAudited = [];
        foreach ($this->getMetadata()->get(['scopes']) as $scopeKey => $scopeDefs) {
            if (!empty($scopeDefs['defaultRelationAudited'])) {
                $defaultRelationScopeAudited[] = $scopeKey;
            }
        }

        if ($entity->get('type') === 'linkMultiple' && in_array($entity->get('foreignEntityId'), $defaultRelationScopeAudited)) {
            $fieldDefs = $this->getMetadata()->get(['entityDefs', $entity->get('entityId'), 'fields', $entity->get('code')]);
            if (!isset($fieldDefs['isAuditableRelation'])) {
                $entity->set('isAuditableRelation', true);
            }
        }
    }

    protected function clearEntityScriptFields(OrmEntity $entity): void
    {
        if ($this->getMetadata()->get(['scopes', $entity->get('entityId'), 'type']) === 'ReferenceData') {
            return;
        }

        if ($entity->get('type') !== 'script' || $entity->isNew()) {
            return;
        }

        $repository = $this->getEntityManager()->getRepository($entity->get('entityId'));

        if ($entity->isAttributeChanged('script')) {
            $repository->clearEntityField($entity->get('code'));
        }

        if ($entity->get('isMultilang') && !empty($this->getConfig()->get('isMultilangActive'))) {
            foreach ($this->getConfig()->get('inputLanguageList', []) as $code) {
                if ($entity->isAttributeChanged('script' . ucfirst(Util::toCamelCase(strtolower($code))))) {
                    $field = $entity->get('code') . ucfirst(Util::toCamelCase(strtolower($code)));
                    $repository->clearEntityField($field);
                }
            }
        }
    }

    protected function getDataManager(): DataManager
    {
        return $this->container->get('dataManager');
    }

    protected function getTranslationRepository(): Translation
    {
        return $this->getEntityManager()->getRepository('Translation');
    }
}
