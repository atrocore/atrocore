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
use Atro\Core\Exceptions\Error;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\Exceptions\NotUnique;
use Atro\Core\FileStorage\FileStorageInterface;
use Atro\Core\FileStorage\HasBasketInterface;
use Atro\Core\Templates\Repositories\Hierarchy;
use Atro\Core\Utils\Database\DBAL\Schema\Converter;
use Atro\Entities\Storage as StorageEntity;
use Atro\Entities\Folder as FolderEntity;
use Atro\ORM\DB\RDB\Mapper;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\Entity;

class Folder extends Hierarchy
{
    protected array $hierarchyData = [];
    protected array $loadedHierarchyIds = [];

    public function loadHierarchyData($ids)
    {
        if (empty($ids)) {
            return;
        }
        if (is_string($ids)) {
            $ids = [$ids];
        }

        $ids = array_unique($ids);
        $idsToLoad = array_diff($ids, $this->loadedHierarchyIds);

        if (empty($idsToLoad)) {
            return;
        }

        if (Converter::isSqlRecursiveAvailable($this->getConnection())) {
            $sql = <<<SQL
WITH RECURSIVE parent_tree AS (
    SELECT f.id      AS entity_id,
           f.parent_id,
           f.name    AS entity_name,
           f1.name   AS parent_name
    FROM folder f
    INNER JOIN folder f1 ON f.parent_id = f1.id
    WHERE f.id IN (:ids)
      AND f.parent_id <> f.id
      AND f.deleted = :false
      AND f1.deleted = :false

    UNION ALL

    SELECT f.id    AS entity_id,
           f.parent_id,
           f.name  AS entity_name,
           f1.name AS parent_name
    FROM folder f
    INNER JOIN folder f1 ON f.parent_id = f1.id
    JOIN parent_tree pt ON f.id = pt.parent_id
    WHERE f.id <> f.parent_id
      AND f.deleted = :false
      AND f1.deleted = :false
)
SELECT *
FROM parent_tree
SQL;

            $records = $this->getEntityManager()->getConnection()->executeQuery(
                $sql,
                ['ids' => $idsToLoad, 'false' => false],
                ['ids' => Mapper::getParameterType($idsToLoad), 'false' => ParameterType::BOOLEAN]
            )->fetchAllAssociative();
        } else {
            if (!empty($this->loadedHierarchyIds)) {
                return;
            }

            $records = $this->getEntityManager()->getConnection()->createQueryBuilder()
                ->select('f.parent_id, f1.name as parent_name, f.id as entity_id, f.name as entity_name')
                ->from('folder', 'f')
                ->innerJoin('f', 'folder', 'f1', 'f1.id=f.parent_id')
                ->where('f.deleted=:false')
                ->andWhere('f1.deleted=:false')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        }

        foreach ($records as &$record) {
            $this->hierarchyData[$record['entity_id']] = &$record;
        }

        $this->loadedHierarchyIds = array_merge($this->loadedHierarchyIds, $idsToLoad);
    }

    public function getFolderHierarchyData(string $folderId): array
    {
        $hierarchyData = $this->hierarchyData;

        $path = [];
        $id = $folderId;
        while (true) {
            if (!isset($hierarchyData[$id]) || $hierarchyData[$id]['parent_id'] === $hierarchyData[$id]['entity_id']) {
                break;
            }
            $path[] = [
                'id'         => $hierarchyData[$id]['entity_id'],
                'name'       => $hierarchyData[$id]['entity_name'],
                'parentId'   => $hierarchyData[$id]['parent_id'],
                'parentName' => $hierarchyData[$id]['parent_name'],
            ];
            $id = $hierarchyData[$id]['parent_id'];
        }

        return $path;
    }

    public function getRootStorage(): StorageEntity
    {
        $storage = $this->getEntityManager()->getRepository('Storage')->where(['folderId' => ''])->findOne();
        if (empty($storage)) {
            throw new Error("No Storage found.");
        }

        return $storage;
    }

    public function getFolderStorage(string $folderId): StorageEntity
    {
        if (empty($folderId)) {
            return $this->getRootStorage();
        }

        $folder = $this->get($folderId);
        if (empty($folder)) {
            throw new NotFound("Folder '{$folderId}' does not exist.");
        }

        $storage = $folder->get('storage');
        if (empty($storage)) {
            throw new NotFound("Storage '{$folder->get('storageId')}' does not exist.");
        }

        return $storage;
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        if ($entity->get('code') === '') {
            $entity->set('code', null);
        }

        if ($entity->isNew()) {
            $parent = $entity->getParent();
            if (empty($parent)) {
                $entity->set('storageId', $this->getRootStorage()->get('id'));
            } else {
                $entity->set('storageId', $parent->get('storageId'));
            }
            $this->createItem($entity);

            // create origin file
            if (empty($options['scanning']) && !$this->getStorage($entity)->createFolder($entity)) {
                throw new BadRequest($this->container->get('language')->translate('folderCreateFailed', 'exceptions', 'Folder'));
            }

            parent::beforeSave($entity, $options);

            return;
        }

        parent::beforeSave($entity, $options);

        if ($entity->isAttributeChanged('parentId')) {
            $this->validateMoveStorage($entity);
        }

        if ($entity->isAttributeChanged('name') || $entity->isAttributeChanged('parentId')) {
            $this->updateItem($entity);
        }

        if ($entity->isAttributeChanged('parentId')) {
            $this->moveItem($entity, $options);
        }

        if ($entity->isAttributeChanged('name') && !$this->getStorage($entity)->renameFolder($entity)) {
            throw new BadRequest($this->container->get('language')->translate('folderRenameFailed', 'exceptions', 'File'));
        }
    }

    protected function beforeRemove(Entity $entity, array $options = [])
    {
        $storage = $this->getEntityManager()->getRepository('Storage')
            ->where(['folderId' => $entity->get('id')])
            ->findOne();

        if (!empty($storage)) {
            throw new BadRequest("Storage '{$storage->get('name')}' uses this folder.");
        }

        // delete all files inside folder
        $this->deleteFiles($entity);

        // delete children folders
        $this->deleteChildrenFolders($entity);

        parent::beforeRemove($entity, $options);
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $this->removeItem($entity);

        $storage = $this->getStorage($entity);
        if ($storage instanceof HasBasketInterface) {
            if (!$storage->deleteFolder($entity)) {
                throw new BadRequest($this->container->get('language')->translate('folderDeleteFailed', 'exceptions', 'File'));
            }
        } else {
            if (property_exists($entity, '_scan')) {
                $this->isScanning = true;
            }

            $this->deleteFromDb($entity->get('id'));
        }
    }

    protected function afterRestore($entity)
    {
        $this->restoreItem($entity);
        $this->getStorage($entity)->restoreFolder($entity);
    }

    public function deleteFiles(FolderEntity $folder): void
    {
        while (true) {
            $files = $this->getEntityManager()->getRepository('File')
                ->where(['folderId' => $folder->get('id')])
                ->limit(0, 20000)
                ->find();

            if (empty($files[0])) {
                break;
            }
            foreach ($files as $file) {
                if (property_exists($folder, '_scan')) {
                    $file->_scan = $folder->_scan;
                }
                $this->getEntityManager()->removeEntity($file);
            }
        }
    }

    public function deleteChildrenFolders(FolderEntity $folder): void
    {
        $children = $folder->get('children');
        if (!empty($children[0])) {
            foreach ($children as $child) {
                if (property_exists($folder, '_scan')) {
                    $child->_scan = $folder->_scan;
                }
                $this->getEntityManager()->removeEntity($child);
            }
        }
    }

    public function save(Entity $entity, array $options = [])
    {
        $connection = $this->getDbal();
        $connection->beginTransaction();
        try {
            $res = parent::save($entity, $options);
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        $connection->commit();

        return $res;
    }

    public function remove(Entity $entity, array $options = [])
    {
        $connection = $this->getDbal();
        $connection->beginTransaction();
        try {
            $res = parent::remove($entity, $options);
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        $connection->commit();

        return $res;
    }

    protected function validateMoveStorage(Entity $entity): void
    {
        $parentStorage = $this->getFolderStorage((string)$entity->get('parentId'));
        if ($parentStorage->get('id') !== $entity->get('storageId')) {
            throw new BadRequest($this->container->get('language')->translate('itemCannotBeMovedToAnotherStorage', 'exceptions', 'Storage'));
        }
    }

    protected function moveItem(Entity $entity, array $options): void
    {
        if (!empty($options['scanning'])) {
            return;
        }

        if (!$this->getStorage($entity)->moveFolder($entity->get('id'), (string)$entity->getFetched('parentId'), (string)$entity->get('parentId'))) {
            throw new BadRequest($this->container->get('language')->translate('folderMoveFailed', 'exceptions', 'Folder'));
        }
    }

    public function createItem(Entity $entity): void
    {
        $storage = $entity->getStorage();
        if (empty($storage)) {
            return;
        }

        if ($storage->get('type') === 'local' && empty($storage->getSubtype()->get('syncFolders'))) {
            return;
        }

        $fileFolderLinker = $this->getEntityManager()->getRepository('FileFolderLinker')->get();
        $fileFolderLinker->set([
            'name'     => $entity->get('name'),
            'parentId' => (string)$entity->get('parentId'),
            'folderId' => $entity->get('id')
        ]);

        try {
            $this->getEntityManager()->saveEntity($fileFolderLinker);
        } catch (UniqueConstraintViolationException $e) {
            throw new NotUnique($this->container->get('language')->translate('suchItemNameCannotBeUsedHere', 'exceptions'));
        }
    }

    public function updateItem(Entity $entity): void
    {
        $storage = $entity->getStorage();
        if (empty($storage)) {
            return;
        }

        if ($storage->get('type') === 'local' && empty($storage->getSubtype()->get('syncFolders'))) {
            return;
        }

        $fileFolderLinker = $this->getEntityManager()->getRepository('FileFolderLinker')
            ->where(['folderId' => $entity->get('id')])
            ->findOne();

        if (empty($fileFolderLinker)) {
            return;
        }

        $fileFolderLinker->set('name', $entity->get('name'));
        $fileFolderLinker->set('parentId', (string)$entity->get('parentId'));

        try {
            $this->getEntityManager()->saveEntity($fileFolderLinker);
        } catch (UniqueConstraintViolationException $e) {
            throw new NotUnique($this->container->get('language')->translate('suchItemNameCannotBeUsedHere', 'exceptions'));
        }
    }

    public function deleteFromDb(string $id): bool
    {
        $this->deleteItemPermanently($id);

        return parent::deleteFromDb($id);
    }

    public function removeItem(Entity $entity): void
    {
        $storage = $entity->getStorage();
        if (empty($storage)) {
            return;
        }

        if ($storage->get('type') === 'local' && empty($storage->getSubtype()->get('syncFolders'))) {
            return;
        }

        $fileFolderLinker = $this->getEntityManager()->getRepository('FileFolderLinker')
            ->where(['folderId' => $entity->get('id')])
            ->findOne();

        if (empty($fileFolderLinker)) {
            return;
        }

        $this->getEntityManager()->removeEntity($fileFolderLinker);
    }

    public function restoreItem(Entity $entity): void
    {
        $storage = $entity->getStorage();
        if (empty($storage)) {
            return;
        }

        if ($storage->get('type') === 'local' && empty($storage->getSubtype()->get('syncFolders'))) {
            return;
        }

        $fileFolderLinker = $this->getEntityManager()->getRepository('FileFolderLinker')->get();
        $fileFolderLinker->set([
            'name'     => $entity->get('name'),
            'parentId' => (string)$entity->get('parentId'),
            'folderId' => $entity->get('id')
        ]);

        try {
            $this->getEntityManager()->saveEntity($fileFolderLinker);
        } catch (UniqueConstraintViolationException $e) {
            throw new NotUnique($this->container->get('language')->translate('suchItemNameCannotBeUsedHere', 'exceptions'));
        }
    }

    public function deleteItemPermanently(string $folderId): void
    {
        /** @var \Atro\Entities\Folder $folder */
        $folder = $this
            ->getMapper()
            ->selectById($this->getEntityFactory()->create($this->entityType), $folderId, ['withDeleted' => true]);
        if (!empty($folder)) {
            if (!empty($this->isScanning)) {
                $folder->_scan = true;
                unset($this->isScanning);
            }
            $this->getStorage($folder)->deleteFolderPermanently($folder);
        }

        $this->getConnection()->createQueryBuilder()
            ->delete('file_folder_linker')
            ->where('folder_id = :folderId')
            ->andWhere('file_id IS NULL')
            ->setParameter('folderId', $folderId)
            ->executeQuery();
    }

    public function getStorage(FolderEntity $folder): FileStorageInterface
    {
        return $this->getEntityManager()->getRepository('Storage')->getFileStorage($folder->get('storageId'));
    }
}
