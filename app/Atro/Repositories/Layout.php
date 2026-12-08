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

use Atro\Core\EventManager\Event;
use Atro\Core\Templates\Repositories\Base;
use Atro\Core\DataManager;
use Espo\ORM\Entity;

class Layout extends Base
{
    public function saveContent(Entity $entity, array $data): bool
    {
        $connection = $this->getDbal();
        $connection->beginTransaction();
        try {
            $reelType = $this->getMetadata()->get("clientDefs.{$entity->get('entity')}.additionalLayouts.{$entity->get('viewType')}", $entity->get('viewType'));

            switch ($reelType) {
                case 'list':
                case 'navigation':
                case 'insights':
                case 'selection':
                case 'kanban':
                    $repository = $this->getEntityManager()->getRepository('LayoutListItem');
                    $listItems = $repository->where(['layoutId' => $entity->get('id')])->find() ?? [];
                    $processedItems = [];
                    $listItemKeys = $this->getListItemKeys((string)$entity->get('viewType'));

                    foreach ($data as $index => $item) {
                        $listItemEntity = null;
                        if (!empty($item['id'])) {
                            foreach ($listItems as $listItem) {
                                if ($listItem->get('id') === $item['id']) {
                                    $listItemEntity = $listItem;
                                    $processedItems[] = $listItem;
                                }
                            }
                        }
                        if (empty($listItemEntity)) {
                            $listItemEntity = $repository->get();
                        }

                        $values = [
                            'layoutId'  => $entity->get('id'),
                            'sortOrder' => $index,
                        ];
                        foreach ($listItemKeys as $key) {
                            $values[$key] = $item[$key] ?? $this->getListItemKeyDefault($key);
                        }
                        $listItemEntity->set($values);

                        $this->getEntityManager()->saveEntity($listItemEntity);
                    }

                    foreach ($listItems as $listItem) {
                        if (!in_array($listItem, $processedItems)) {
                            $this->getEntityManager()->removeEntity($listItem);
                        }
                    }
                    break;
                case 'summary':
                case 'detail':
                    $repository = $this->getEntityManager()->getRepository('LayoutSection');
                    $rowItemRepository = $this->getEntityManager()->getRepository('LayoutRowItem');
                    $sections = $repository->where(['layoutId' => $entity->get('id')])->find() ?? [];
                    $processedSections = [];

                    foreach ($data as $index => $item) {
                        if (empty($item['id'])) {
                            $section = $repository->get();
                        } else {
                            foreach ($sections as $s) {
                                if ($s->get('id') === $item['id']) {
                                    $section = $s;
                                    $processedSections[] = $section;
                                    break;
                                }
                            }
                            if (empty($section)) {
                                continue;
                            }
                        }
                        $section->set([
                            'layoutId'  => $entity->get('id'),
                            'name'      => $item['label'],
                            'style'     => $item['style'] ?? null,
                            'sortOrder' => $index,
                        ]);
                        $this->getEntityManager()->saveEntity($section);

                        //create row items
                        $rowItems = $rowItemRepository->where(['sectionId' => $section->get('id')])->find() ?? [];
                        $processedItems = [];
                        foreach ($item['rows'] as $rowIndex => $row) {
                            foreach ($row as $columnIndex => $column) {
                                if (!empty($column)) {
                                    $rowItemEntity = null;
                                    foreach ($rowItems as $rowItem) {
                                        if (!empty($column['id']) && $rowItem->get('id') === $column['id']) {
                                            $rowItemEntity = $rowItem;
                                            $processedItems[] = $rowItem;
                                            break;
                                        }
                                    }
                                    // create new entity
                                    if (empty($rowItemEntity)) {
                                        $rowItemEntity = $rowItemRepository->get();
                                    }
                                    $rowItemEntity->set([
                                        'sectionId'   => $section->get('id'),
                                        'name'        => $column['name'] ?? '',
                                        'rowIndex'    => $rowIndex,
                                        'columnIndex' => $columnIndex,
                                        'fullWidth'   => $column['fullWidth'] ?? false,
                                    ]);
                                    $this->getEntityManager()->saveEntity($rowItemEntity);
                                }
                            }
                        }

                        foreach ($rowItems as $rowItem) {
                            if (!in_array($rowItem, $processedItems)) {
                                // delete item
                                $this->getEntityManager()->removeEntity($rowItem);
                            }
                        }
                    }

                    foreach ($sections as $section) {
                        if (!in_array($section, $processedSections)) {
                            // delete section
                            $this->getEntityManager()->removeEntity($section);
                        }
                    }
                    break;
                case 'relationships':
                case 'selectionRelations':
                    $repository = $this->getEntityManager()->getRepository('LayoutRelationshipItem');
                    $relationshipItems = $repository->where(['layoutId' => $entity->get('id')])->find() ?? [];
                    $processedRelationships = [];

                    foreach ($data as $index => $item) {
                        $relationshipItemEntity = null;
                        if (!empty($item['id'])) {
                            foreach ($relationshipItems as $relationshipItem) {
                                if ($relationshipItem->get('id') === $item['id']) {
                                    $relationshipItemEntity = $relationshipItem;
                                    $processedRelationships[] = $relationshipItem;
                                }
                            }
                        }
                        if (empty($relationshipItemEntity)) {
                            $relationshipItemEntity = $repository->get();
                        }

                        $relationshipItemEntity->set([
                            'layoutId'            => $entity->get('id'),
                            'name'                => $item['name'],
                            'style'               => $item['style'] ?? '',
                            'hiddenPerDefault'    => $item['hiddenPerDefault'] ?? false,
                            'showArchivedRecords' => !empty($item['showArchivedRecords']) && $this->isArchiveAvailable((string)$entity->get('entity'), (string)$item['name']),
                            'sortOrder'           => $index,
                        ]);

                        $this->getEntityManager()->saveEntity($relationshipItemEntity);
                    }

                    foreach ($relationshipItems as $relationshipItem) {
                        if (!in_array($relationshipItem, $processedRelationships)) {
                            $this->getEntityManager()->removeEntity($relationshipItem);
                        }
                    }
                    break;
            }

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            return false;
        }
        return true;
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        $entity->set('hash', self::generateHash($entity));

        parent::beforeSave($entity, $options);
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        switch ($entity->get('viewType')) {
            case 'list';
                $this->getEntityManager()->getRepository('LayoutListItem')
                    ->where(['layoutId' => $entity->get('id')])
                    ->removeCollection();
                break;
            case 'rightSidePanel':
            case 'detail':
                $this->getEntityManager()->getRepository('LayoutSection')
                    ->where(['layoutId' => $entity->get('id')])
                    ->removeCollection();
                break;
            case 'relationships':
                $this->getEntityManager()->getRepository('LayoutRelationshipItem')
                    ->where(['layoutId' => $entity->get('id')])
                    ->removeCollection();
                break;
        }
    }

    protected function isArchiveAvailable(string $entityName, string $link): bool
    {
        $foreignEntity = $this->getMetadata()->get(['entityDefs', $entityName, 'links', $link, 'entity']);

        return !empty($foreignEntity) && !empty($this->getMetadata()->get(['scopes', $foreignEntity, 'hasArchive']));
    }

    public static function generateHash(Entity $entity, $forUser = false): string
    {
        $fields = [
            "layoutProfileId",
            "entity",
            "relatedEntity",
            "relatedLink",
            "viewType"
        ];
        if ($forUser) {
            $fields[] = "userId";
        }
        $text = join("\n", array_map(function ($field) use ($entity) {
            return empty($entity->get($field)) ? "" : $entity->get($field);
        }, $fields));
        return md5('atrocore_salt' . $text);
    }

    /**
     * The keys an item of a list layout keeps - the only place they are listed. A module adds a key of its own by
     * a listener of Layout.getListItemKeys, the key has to be a field of LayoutListItem.
     *
     * @return string[]
     */
    public function getListItemKeys(string $viewType): array
    {
        $keys = $viewType === 'kanban'
            ? ['name', 'link', 'align', 'width', 'isLarge', 'cssStyle']
            : ['name', 'link', 'align', 'width', 'widthPx', 'notSortable', 'editable', 'attributeId'];

        $event = new Event(['viewType' => $viewType, 'keys' => $keys]);

        return $this->container->get('eventManager')->dispatch('Layout', 'getListItemKeys', $event)->getArgument('keys');
    }

    protected function getListItemKeyDefault(string $key): mixed
    {
        return $this->getMetadata()->get(['entityDefs', 'LayoutListItem', 'fields', $key, 'type']) === 'bool' ? false : null;
    }
}
