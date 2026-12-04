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
use Atro\Core\Utils\Language;
use Atro\ORM\DB\RDB\Mapper;
use Doctrine\DBAL\Query\QueryBuilder;
use Espo\ORM\IEntity;

class LinkMultipleType extends AbstractFieldType
{
    protected string $column = 'json_value';
    private array $cachedCollection = [];

    public function convert(IEntity $entity, array $row, array &$attributesDefs, bool $skipValueProcessing = false): void
    {
        $name = AttributeFieldConverter::prepareFieldName($row);

        $data          = @json_decode($row['data'], true);
        $attributeData = $data['field'] ?? null;
        $entityName    = $this->getSetting($row, 'entityType') ?? null;
        $foreignName   = $this->getSetting($row, 'entityField') ?? 'name';

        $entity->fields[$name . 'Ids'] = [
            'type'                     => 'jsonArray',
            'name'                     => $name,
            'attributeId'              => $row['id'],
            'column'                   => "json_value",
            'required'                 => !empty($row['is_required']),
            'fullWidth'                => !empty($attributeData['fullWidth']),
            'modifiedExtendedDisabled' => !empty($row['modified_extended_disabled']),
            'duplicateIgnore'          => !empty($row['duplicate_ignore']),
            'inheritanceDisabled'      => !empty($row['disable_inheritance']),
            'isLinkMultipleIdList'     => true
        ];

        $entity->fields[$name . 'Names'] = [
            'type'        => 'jsonObject',
            'attributeId' => $row['id'],
            'notStorable' => true
        ];

        $entity->fields[$name] = [
            'type'                     => 'jsonArray',
            'attributeId'              => $row['id'],
            'isLinkMultipleCollection' => true,
            'notStorable'              => true
        ];

        if (empty($skipValueProcessing)) {
            $value = $row[$entity->fields[$name . 'Ids']['column']] ?? null;
            if ($value !== null) {
                $value = @json_decode((string)$value, true);
            }

            if (!empty($this->getSetting($row, 'dropdown'))) {
                $entity->set($name . 'Ids', is_array($value) ? $value : []);
            } else {
                $entity->set($name . 'Ids', !empty($value) ? $value : null);
            }

            if (!empty($value) && !empty($entityName)) {
                $localizedNameColumn = Language::getLocalizedFieldName($this->em->getContainer(), $entityName, $foreignName);
                $columns             = array_unique(['id', $foreignName, $localizedNameColumn]);

                $collectionDefs = $this->em->getContainer()->get('metadata')->get(['entityDefs', $entityName, 'collection']);
                $defs           = [];
                if (!empty($collectionDefs['sortBy'])) {
                    $orderBy = $collectionDefs['sortBy'];
                    $order   = 'ASC';
                    if ($collectionDefs['asc'] === false) {
                        $order = 'DESC';
                    }
                    if (!empty($this->em->getContainer()->get('metadata')->get(['entityDefs', $entityName, 'fields', $orderBy]))) {
                        $defs['orderBy'] = $orderBy;
                        $defs['order']   = $order;
                    }
                }

                $collection = $this->em->getRepository($entityName)
                    ->select($columns)
                    ->where(['id' => $value])
                    ->find($defs);

                $names = [];
                foreach ($collection as $foreign) {
                    $names[$foreign->get('id')] = empty($foreign->get($localizedNameColumn)) ? $foreign->get($foreignName) : $foreign->get($localizedNameColumn);
                }

                if (!empty($defs)) {
                    // fix sort order for ids
                    $ids = array_keys($names);
                    foreach ($value as $id) {
                        if (!in_array($id, $ids)) {
                            $ids[] = $id;
                        }
                    }

                    $entity->set($name . 'Ids', $ids);
                }
                $entity->set($name . 'Names', $names);
            }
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
            'type'                      => 'linkMultiple',
            'entity'                    => $entityName,
            'foreignName'               => $foreignName,
            'required'                  => !empty($row['is_required']),
            'readOnly'                  => !empty($row['is_read_only']),
            'protected'                 => !empty($row['is_protected']),
            'label'                     => $row[$this->prepareKey('name', $row)],
            'dropdown'                  => !empty($this->getSetting($row, 'dropdown')),
            'tooltip'                   => !empty($row[$this->prepareKey('tooltip', $row)]),
            'tooltipText'               => $row[$this->prepareKey('tooltip', $row)],
            'notSortable'               => true,
            'conditionalProperties'     => $this->prepareConditionalProperties($row),
            'modifiedExtendedDisabled'  => !empty($row['modified_extended_disabled']),
            'duplicateIgnore'           => !empty($row['duplicate_ignore']),
            'inheritanceDisabled'       => !empty($row['disable_inheritance']),
            'where'                     => $data['where'] ?? [],
            'selectPageSize'            => $this->getSetting($row, 'selectPageSize') ?? null
        ];

        if (!empty($row['disable_field_value_lock'])) {
            $entity->entityDefs['fields'][$name]['disableFieldValueLock'] = true;
        }

        if (!empty($this->getSetting($row, 'dropdown'))) {
            $entity->entityDefs['fields'][$name]['view'] = "views/fields/link-multiple-dropdown";
        }

        $attributesDefs[$name] = $entity->entityDefs['fields'][$name];
    }

    public function select(array $row, string $alias, QueryBuilder $qb, Mapper $mapper, array $params): void
    {
        $name = AttributeFieldConverter::prepareFieldName($row);

        $qb->addSelect("{$alias}.json_value as " . $mapper->getQueryConverter()->fieldToAlias($name . 'Ids'));
    }

    public function afterSelect(IEntity $entity, string $name, array $dataArr): void
    {
        $ids = $entity->get($name . 'Ids');
        if (empty($ids)) {
            return;
        }

        $entityName = $entity->entityDefs['fields'][$name]['entity'] ?? null;
        if (empty($entityName)) {
            return;
        }
        $foreignName         = $entity->entityDefs['fields'][$name]['foreignName'] ?? 'name';
        $localizedNameColumn = Language::getLocalizedFieldName($this->em->getContainer(), $entityName, $foreignName);

        $names = [];
        foreach ($ids as $id) {
            if (!isset($this->cachedCollection[$entityName][$id])) {
                $this->cachedCollection[$entityName][$id] = null;

                $allIds = [];
                foreach ($dataArr as $row) {
                    $rowIds = @json_decode($row[$name . 'Ids'], true);
                    if (is_array($rowIds)) {
                        $allIds = array_merge($ids, $rowIds);
                    }
                }

                if (!empty($allIds)) {
                    $columns = array_unique(['id', $foreignName, $localizedNameColumn]);

                    foreach ($this->em->getRepository($entityName)->select($columns)->where(['id' => $allIds])->find() as $foreign) {
                        $this->cachedCollection[$entityName][$foreign->id] = $foreign;
                    }
                }
            }

            $foreign    = $this->cachedCollection[$entityName][$id] ?? null;
            $names[$id] = !empty($foreign) ? (empty($foreign->get($localizedNameColumn)) ? $foreign->get($foreignName) : $foreign->get($localizedNameColumn)) : $id;
        }

        if (!empty($names)) {
            $entity->set($name . 'Names', $names);
        }
    }

    protected function convertWhere(IEntity $entity, array $attribute, array $item): array
    {
        if ($item['type'] === 'isNull') {
            return [
                'type'  => 'or',
                'value' => [
                    ['type' => 'isNull', 'attribute' => 'jsonValue'],
                    ['type' => 'equals', 'attribute' => 'jsonValue', 'value' => '[]'],
                ]
            ];
        }

        if ($item['type'] === 'isNotNull') {
            return [
                'type'  => 'and',
                'value' => [
                    ['type' => 'isNotNull', 'attribute' => 'jsonValue'],
                    ['type' => 'notEquals', 'attribute' => 'jsonValue', 'value' => '[]'],
                ]
            ];
        }

        $where = [
            'type'  => $item['type'] === 'linkedWith' ? 'or' : 'and',
            'value' => []
        ];

        $values = (empty($item['value'])) ? [md5('no-such-value-' . time())] : $item['value'];

        foreach ($values as $value) {
            // escape slashes to search in escaped json
            $value            = str_replace('\\', '\\\\\\\\', $value);
            $value            = str_replace("/", "\\\\/", $value);
            $where['value'][] = [
                'type'      => $item['type'] === 'notLinkedWith' ? 'notLike' : 'like',
                'attribute' => 'jsonValue',
                'value'     => "%\"$value\"%"
            ];
        }
        return $where;
    }
}
