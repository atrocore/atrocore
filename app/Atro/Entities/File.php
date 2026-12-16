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

namespace Atro\Entities;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Templates\Entities\Base;
use Atro\Core\Utils\Util;

class File extends Base
{
    protected $entityType = "File";

    protected ?Storage $storage = null;

    public function getStorage(): ?Storage
    {
        if ($this->storage === null) {
            $this->storage = $this->getEntityManager()->getRepository('Storage')->get($this->get('storageId'));
        }

        return $this->storage;
    }

    public function getContents(): string
    {
        return $this->getEntityManager()->getRepository($this->entityType)->getContents($this);
    }

    public function getFilePath(): string
    {
        return $this->getEntityManager()->getRepository($this->entityType)->getFilePath($this);
    }

    public function getDownloadUrl(): ?string
    {
        return $this->getEntityManager()->getRepository($this->entityType)->getDownloadUrl($this);
    }

    public function getSmallThumbnailUrl(): ?string
    {
        return $this->getEntityManager()->getRepository($this->entityType)->getSmallThumbnailUrl($this);
    }

    public function getMediumThumbnailUrl(): ?string
    {
        return $this->getEntityManager()->getRepository($this->entityType)->getMediumThumbnailUrl($this);
    }

    public function getLargeThumbnailUrl(): ?string
    {
        return $this->getEntityManager()->getRepository($this->entityType)->getLargeThumbnailUrl($this);
    }

    public function getPathsData(?string $entityName = null, ?string $entityRecordId = null): array
    {
        return $this->getEntityManager()->getRepository($this->entityType)->getPathsData($this, $entityName, $entityRecordId);
    }

    public function findOrCreateLocalFilePath(string $tmpDir): string
    {
        $storage = $this->getStorage();
        if (empty($storage)) {
            throw new BadRequest("File has no storage");
        }
        if ($storage->get('type') === 'local') {
            $path = $this->getFilePath();
        } else {
            // create copy of file in tmp dir
            $storageInterface = $this->getEntityManager()->getContainer()->get($storage->get('type') . 'Storage');
            $stream = $storageInterface->getStream($this);
            $path = $tmpDir . DIRECTORY_SEPARATOR . $this->get('name');
            $tmpFile = fopen($path, 'w');
            if ($tmpFile === false) {
                throw new \RuntimeException('Failed to open file for writing: ' . $path);
            }
            $stream->rewind();
            while (!$stream->eof()) {
                fwrite($tmpFile, $stream->read(8192));
            }
            fclose($tmpFile);
        }

        return $path;
    }

    public function isImage(): bool
    {
        return str_starts_with($this->get('mimeType'), 'image/');
    }

    public function isPdf(): bool
    {
        return $this->get('mimeType') == 'application/pdf';
    }

    public function isStorageAvailable(): bool
    {
        $storageInterface = $this->getEntityManager()->getContainer()->get($this->getStorage()->get('type') . 'Storage');
        return $storageInterface->isAvailable($this->getStorage());
    }

    public static function prepareThumbnailUrlFieldName(string $size): string
    {
        $size = preg_replace('/[^A-Za-z0-9]+/', '_', $size);

        return Util::toCamelCase(strtolower($size)) . 'ThumbnailUrl';
    }
}
