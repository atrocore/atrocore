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

namespace Atro\Core\AttributeFieldTypes;

use Atro\Core\AttributeFieldConverter;
use Atro\Core\Container;
use Atro\Core\Utils\Language;
use Atro\Core\Utils\Util;
use Atro\ORM\DB\RDB\Mapper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Espo\ORM\IEntity;

class LinkType extends AbstractFieldType
{
    protected string $column = 'reference_value';
    protected Connection $conn;

    public function __construct(Container $container)
    {
        parent::__construct($container);

        $this->conn = $container->get('dbal');
    }

    public function convert(IEntity $entity, array $row, array &$attributesDefs, bool $skipValueProcessing = false): void
    {
        $name          = AttributeFieldConverter::prepareFieldName($row);
        $data          = @json_decode($row['data'], true);
        $attributeData = $data['field'] ?? null;
        $entityName    = $this->getForeignEntityName($row);
        $foreignName   = $this->getForeignName($row);

        $this->addValueFields($entity, $row, $name, '', $skipValueProcessing);

        if (empty($entityName)) {
            return;
        }

        $entity->entityDefs['fields'][$name] = [
            'attributeId'               => $row['id'],
            'attributeValueId'          => $row['av_id'] ?? null,
            'classificationAttributeId' => $row['classification_attribute_id'] ?? null,
            'classificationId'          => $row['classification_id'] ?? null,
            'attributePanelId'          => $row['attribute_panel_id'] ?? null,
            'sortOrder'                 => $row['sort_order'] ?? null,
            'sortOrderInAttributeGroup' => $row['sort_order_in_attribute_group'] ?? null,
            'attributeGroup'            => [
                'id'        => $row['attribute_group_id'] ?? null,
                'name'      => $row['attribute_group_name'] ?? null,
                'sortOrder' => $row['attribute_group_sort_order'] ?? null,
            ],
            'channelId'                 => $row['channel_id'] ?? null,
            'channelName'               => $row['channel_name'] ?? null,
            'type'                      => 'link',
            'entity'                    => $entityName,
            'foreignName'               => $foreignName,
            'dropdown'                  => $this->getSetting($row, 'dropdown') ?? null,
            'required'                  => !empty($row['is_required']),
            'readOnly'                  => !empty($row['is_read_only']),
            'protected'                 => !empty($row['is_protected']),
            'label'                     => $row[$this->prepareKey('name', $row)],
            'tooltip'                   => !empty($row[$this->prepareKey('tooltip', $row)]),
            'tooltipText'               => $row[$this->prepareKey('tooltip', $row)],
            'fullWidth'                 => !empty($attributeData['fullWidth']),
            'conditionalProperties'     => $this->prepareConditionalProperties($row),
            'modifiedExtendedDisabled'  => !empty($row['modified_extended_disabled']),
            'duplicateIgnore'           => !empty($row['duplicate_ignore']),
            'inheritanceDisabled'       => !empty($row['disable_inheritance']),
            'where'                     => $data['where'] ?? [],
            'selectPageSize'            => $this->getSetting($row, 'selectPageSize') ?? null
        ];

        if (!empty($this->getSetting($row, 'dropdown'))) {
            $entity->entityDefs['fields'][$name]['view'] = 'views/fields/link-dropdown';
        }

        if (!empty($row['disable_field_value_lock'])) {
            $entity->entityDefs['fields'][$name]['disableFieldValueLock'] = true;
        }

        $attributesDefs[$name] = $entity->entityDefs['fields'][$name];

        if (!empty($row['is_multilang'])) {
            $this->convertLanguages($entity, $row, $attributesDefs, $name, $skipValueProcessing);
        }
    }

    protected function convertLanguages(IEntity $entity, array $row, array &$attributesDefs, string $name, bool $skipValueProcessing): void
    {
        $languages      = $this->getLanguageMap();
        $fieldLanguages = isset($row['active_languages']) ? array_intersect_key($languages, array_flip($row['active_languages'])) : $languages;

        foreach (array_keys($fieldLanguages) as $language) {
            $languageName = $this->getLanguageFieldName($name, $language);

            $this->addValueFields($entity, $row, $languageName, '_' . strtolower($language), $skipValueProcessing);

            $attributesDefs[$languageName] = $entity->entityDefs['fields'][$languageName] = array_merge($entity->entityDefs['fields'][$name], [
                'name'            => $languageName,
                'label'           => $this->getAttributeLabel($row, $language, $languages),
                'multilangField'  => $name,
                'multilangLocale' => $language,
            ]);
        }

        $entity->entityDefs['fields'][$name]['isMultilang'] = true;
        $entity->entityDefs['fields'][$name]['label']       = $this->getAttributeLabel($row, '', $languages);

        $attributesDefs[$name] = $entity->entityDefs['fields'][$name];
    }

    protected function addValueFields(IEntity $entity, array $row, string $name, string $columnSuffix, bool $skipValueProcessing): void
    {
        $column = $this->column . $columnSuffix;

        $entity->fields[$name . 'Id'] = [
            'type'                     => 'varchar',
            'name'                     => $name,
            'attributeId'              => $row['id'],
            'column'                   => $column,
            'required'                 => !empty($row['is_required']),
            'modifiedExtendedDisabled' => !empty($row['modified_extended_disabled']),
            'duplicateIgnore'          => !empty($row['duplicate_ignore']),
            'inheritanceDisabled'      => !empty($row['disable_inheritance'])
        ];

        $entity->fields[$name . 'Name'] = [
            'type'        => 'varchar',
            'attributeId' => $row['id'],
            'notStorable' => true
        ];

        $this->addExtraValueFields($entity, $row, $name);

        if (!$skipValueProcessing) {
            $entity->set($name . 'Id', $row[$column] ?? null);
            $entity->set($name . 'Name', $row['foreign_names'][$row[$column] ?? ''] ?? null);
        }
    }

    protected function addExtraValueFields(IEntity $entity, array $row, string $name): void
    {
        $entity->fields[$name . 'Id']['isLinkEntityId'] = true;

        $entity->fields[$name] = [
            'type'         => 'jsonArray',
            'attributeId'  => $row['id'],
            'isLinkEntity' => true,
            'notStorable'  => true
        ];
    }

    protected function getForeignEntityName(array $row): ?string
    {
        return $this->getSetting($row, 'entityType') ?: null;
    }

    protected function getForeignName(array $row): string
    {
        return $this->getSetting($row, 'entityField') ?? 'name';
    }

    public function getForeignReference(array $row, array $locales): ?array
    {
        $entityName = $this->getForeignEntityName($row);
        $ids        = [$row[$this->column] ?? null];
        if (!empty($row['is_multilang'])) {
            foreach ($locales as $locale) {
                $ids[] = $row["{$this->column}_$locale"] ?? null;
            }
        }

        $ids = array_filter($ids);
        if (empty($entityName) || empty($ids)) {
            return null;
        }

        return ['entityName' => $entityName, 'foreignName' => $this->getForeignName($row), 'ids' => $ids];
    }

    protected function getLanguageFieldName(string $name, string $language): string
    {
        return $name . ucfirst(Util::toCamelCase(strtolower($language)));
    }

    public function select(array $row, string $alias, QueryBuilder $qb, Mapper $mapper, array $params): void
    {
        if (empty($this->getForeignEntityName($row))) {
            return;
        }

        $name = AttributeFieldConverter::prepareFieldName($row);

        $this->selectReference($row, $name, '', $alias, $qb, $mapper, $params);

        if (!empty($row['is_multilang'])) {
            foreach (array_keys($this->getLanguageMap()) as $language) {
                $this->selectReference($row, $this->getLanguageFieldName($name, $language), '_' . strtolower($language), $alias, $qb, $mapper, $params);
            }
        }
    }

    protected function selectReference(array $row, string $name, string $columnSuffix, string $alias, QueryBuilder $qb, Mapper $mapper, array $params): void
    {
        $entityName     = $this->getForeignEntityName($row);
        $foreignName    = $this->getForeignName($row);
        $referenceTable = Util::toUnderScore(lcfirst($entityName));
        $referenceAlias = "{$alias}ref{$columnSuffix}";
        $column         = $this->column . $columnSuffix;

        $qb->leftJoin($alias, $this->conn->quoteIdentifier($referenceTable), $referenceAlias, "{$referenceAlias}.id={$alias}.{$column} AND {$referenceAlias}.deleted=:false AND {$alias}.attribute_id=:{$alias}AttributeId");

        $fieldPath      = "{$referenceAlias}." . $mapper->toDb($foreignName);
        $localizedField = Language::getLocalizedFieldName($this->em->getContainer(), $entityName, $foreignName);

        if ($localizedField !== $foreignName) {
            $localizedFieldPath = "{$referenceAlias}." . $mapper->toDb($localizedField);
            $fieldPath          = "COALESCE(NULLIF(TRIM($localizedFieldPath), ''), $fieldPath)";
        }

        $qb->addSelect("{$referenceAlias}.id as " . $mapper->getQueryConverter()->fieldToAlias($name . 'Id'));
        $qb->addSelect("$fieldPath as " . $mapper->getQueryConverter()->fieldToAlias($name . 'Name'));

        if ($name === $params['orderBy']) {
            $qb->add('orderBy', $mapper->getQueryConverter()->fieldToAlias($name . 'Name') . ' ' . $params['order']);
        }
    }

    public function getSelectCost(array $row): int
    {
        return 3 * (1 + (!empty($row['is_multilang']) ? count($this->getLanguageMap()) : 0));
    }

    protected function convertWhere(IEntity $entity, array $attribute, array $item): array
    {
        $entityName = $this->getForeignEntityName($attribute);
        if (!empty($item['subQuery']) && !empty($entityName)) {
            $this->convertSubquery($entity, $entityName, $item);
        }

        $item['attribute'] = 'referenceValue';

        if (!empty($attribute['is_multilang']) && !empty($item['language']) && $item['language'] !== 'main') {
            $item['attribute'] = $this->getLanguageFieldName($item['attribute'], $item['language']);
        }

        return $item;
    }
}
