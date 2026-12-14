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

namespace Atro\Core\FileStorage;

use Atro\Core\Container;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\Util;
use Atro\Core\Utils\Language;
use Atro\Core\Utils\Metadata;
use Atro\Core\Utils\Thumbnail;
use Atro\Entities\File;
use Atro\Entities\Folder;
use Atro\Entities\Storage;
use Espo\ORM\EntityManager;
use Psr\Http\Message\StreamInterface;

abstract class AbstractRemoteFileStorage implements FileStorageInterface
{
    protected Container $container;

    protected array $connectionCache = [];

    protected ?bool $isAvailable = null;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    abstract public function getCacheDir(): string;

    abstract protected function getConnectionField(): string;

    public function createFolder(Folder $folder): bool
    {
        return true;
    }

    public function renameFolder(Folder $folder): bool
    {
        return true;
    }

    public function moveFolder(string $entityId, string $wasParentId, string $becameParentId): bool
    {
        return true;
    }

    public function deleteFolderPermanently(Folder $folder): bool
    {
        $offset = 0;
        $limit = 20000;
        while (true) {
            $files = $this->getEntityManager()->getRepository('File')
                ->where(['folderId' => $folder->get('id')])
                ->limit($offset, $limit)
                ->order('id')
                ->find();

            if (empty($files[0])) {
                break;
            }

            foreach ($files as $file) {
                $this->deleteFilePermanently($file);
            }

            $offset += $limit;
        }

        return true;
    }

    public function createChunk(\stdClass $input, Storage $storage): array
    {
        $path      = $this->getChunksDir($storage) . DIRECTORY_SEPARATOR . LocalStorage::assertChunkHash($input->fileUniqueHash ?? null);
        $chunkName = LocalStorage::assertChunkName($input->start ?? null);

        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }
        file_put_contents($path . DIRECTORY_SEPARATOR . $chunkName, LocalStorage::parseInputFileContent($input->piece));

        $chunkFiles = Util::scanDir($path);
        sort($chunkFiles);

        $chunks = [];
        foreach ($chunkFiles as $chunkFile) {
            $chunks[] = $chunkFile;
        }

        return $chunks;
    }

    public function deleteCache(Storage $storage): void
    {
        Util::removeDir($this->getCacheDir() . DIRECTORY_SEPARATOR . $storage->get('id'));
    }

    public function getChunksDir(Storage $storage): string
    {
        return $this->getCacheDir() . DIRECTORY_SEPARATOR . $storage->get('id') . DIRECTORY_SEPARATOR . '.chunks';
    }

    public function getThumbnailPdfImageCachePath(File $file): ?string
    {
        return $this->getCacheDir() . DIRECTORY_SEPARATOR . $file->getStorage()->get('id') . DIRECTORY_SEPARATOR . $file->get('id');
    }

    protected function getConnection(Storage $storage)
    {
        if (empty($this->connectionCache[$storage->get('id')])) {
            $connectionEntity = $storage->getSubtype()->get($this->getConnectionField())->getSubtype();
            $this->connectionCache[$storage->get('id')] = $this
                ->container
                ->get('connectionFactory')
                ->create($connectionEntity)
                ->connect($connectionEntity);
        }

        return $this->connectionCache[$storage->get('id')];
    }

    public function isAvailable(Storage $storage): bool
    {
        if ($this->isAvailable !== null) {
            return $this->isAvailable;
        }

        try {
            $connectionEntity = $storage->getSubtype()->get($this->getConnectionField())->getSubtype();
            $this->isAvailable = $this->container->get('connectionFactory')
                ->create($connectionEntity)
                ->testConnection($connectionEntity);
        } catch (\Throwable $e) {
            $this->isAvailable = false;
        }

        return $this->isAvailable;
    }

    public function getStream(File $file): StreamInterface
    {
        return \GuzzleHttp\Psr7\Utils::streamFor($this->getContents($file));
    }

    protected function getThumbnailCreator(): Thumbnail
    {
        return $this->container->get(Thumbnail::class);
    }

    protected function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    protected function getConfig(): Config
    {
        return $this->container->get('config');
    }

    protected function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }

    protected function getLanguage(): Language
    {
        return $this->container->get('language');
    }

    protected function translate(string $key, string $label, string $scope = 'Global'): string
    {
        return $this->getLanguage()->translate($key, $label, $scope);
    }
}
