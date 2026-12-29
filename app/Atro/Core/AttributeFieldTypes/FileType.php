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
use Atro\Core\Utils\Util;
use Atro\ORM\DB\RDB\Mapper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Espo\ORM\IEntity;

class FileType extends AbstractFieldType
{
    protected string $column = 'reference_value';
    protected Connection $conn;

    public function __construct(Container $container)
    {
        parent::__construct($container);

        $this->conn = $container->get('connection');
    }

    public static function getValueSuffixes(?string $fieldType): array
    {
        return $fieldType === 'file' ? ['Id', 'Name', 'PathsData'] : [''];
    }

    public function convert(IEntity $entity, array $row, array &$attributesDefs, bool $skipValueProcessing = false): void
    {
        $name = AttributeFieldConverter::prepareFieldName($row);

        $this->addValueFields($entity, $row, $name, '', $skipValueProcessing);

        $attributeData = @json_decode($row['data'], true)['field'] ?? null;
        $attributesDefs[$name] = $entity->entityDefs['fields'][$name] = [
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
            'type'                      => 'file',
            "fileTypeId"                => $row['file_type_id'] ?? null,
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
            'inheritanceDisabled'       => !empty($row['disable_inheritance'])
        ];


        if (!empty($row['disable_field_value_lock'])) {
            $entity->entityDefs['fields'][$name]['disableFieldValueLock'] = true;
        }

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

        $entity->fields[$name . 'PathsData'] = [
            'type'        => 'jsonObject',
            'attributeId' => $row['id'],
            'notStorable' => true
        ];

        if (!$skipValueProcessing) {
            $entity->set($name . 'Id', $row[$column] ?? null);
            $entity->set($name . 'Name', $row['foreign_names'][$row[$column] ?? ''] ?? null);
        }
    }

    public function getForeignReference(array $row, array $locales): ?array
    {
        $ids = [$row[$this->column] ?? null];
        if (!empty($row['is_multilang'])) {
            foreach ($locales as $locale) {
                $ids[] = $row["{$this->column}_$locale"] ?? null;
            }
        }

        $ids = array_filter($ids);

        return empty($ids) ? null : ['entityName' => 'File', 'foreignName' => 'name', 'ids' => $ids];
    }

    protected function getLanguageFieldName(string $name, string $language): string
    {
        return $name . ucfirst(Util::toCamelCase(strtolower($language)));
    }

    public function select(array $row, string $alias, QueryBuilder $qb, Mapper $mapper, array $params): void
    {
        $name = AttributeFieldConverter::prepareFieldName($row);

        $this->selectFile($name, '', $alias, $qb, $mapper, $params);

        if (!empty($row['is_multilang'])) {
            foreach (array_keys($this->getLanguageMap()) as $language) {
                $this->selectFile($this->getLanguageFieldName($name, $language), '_' . strtolower($language), $alias, $qb, $mapper, $params);
            }
        }
    }

    protected function selectFile(string $name, string $columnSuffix, string $alias, QueryBuilder $qb, Mapper $mapper, array $params): void
    {
        $fileAlias = "{$alias}file{$columnSuffix}";
        $column    = $this->column . $columnSuffix;

        $qb->leftJoin($alias, $this->conn->quoteIdentifier('file'), $fileAlias, "{$fileAlias}.id={$alias}.{$column} AND {$fileAlias}.deleted=:false AND {$alias}.attribute_id=:{$alias}AttributeId");

        $qb->addSelect("{$fileAlias}.id as " . $mapper->getQueryConverter()->fieldToAlias($name . 'Id'));
        $qb->addSelect("{$fileAlias}.name as " . $mapper->getQueryConverter()->fieldToAlias($name . 'Name'));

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
        if (!empty($item['subQuery'])) {
            $this->convertSubquery($entity, 'File', $item);
        }

        $item['attribute'] = 'referenceValue';

        if (!empty($attribute['is_multilang']) && !empty($item['language']) && $item['language'] !== 'main') {
            $item['attribute'] = $this->getLanguageFieldName($item['attribute'], $item['language']);
        }

        return $item;
    }
}
