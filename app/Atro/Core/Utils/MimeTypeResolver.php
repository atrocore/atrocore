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

use Symfony\Component\Mime\MimeTypes;

class MimeTypeResolver
{
    public const DEFAULT_TYPE = 'application/octet-stream';

    public const ACTIVE_TYPE_PATTERN = '#html|xml|svg|javascript|ecmascript|jscript#';

    private ?\finfo $fileInfo = null;

    private ?MimeTypes $mimeTypes = null;

    public function resolveByPath(string $path, string $filename): string
    {
        $contentMimeType = @$this->getFileInfo()->file($path);

        return $this->resolve(is_string($contentMimeType) ? $contentMimeType : null, $filename);
    }

    public function resolveByContents(string $contents, string $filename): string
    {
        $contentMimeType = @$this->getFileInfo()->buffer($contents);

        return $this->resolve(is_string($contentMimeType) ? $contentMimeType : null, $filename);
    }

    protected function resolve(?string $contentMimeType, string $filename): string
    {
        // An inconclusive type is kept too: the extension must not be able to name unknown bytes an image or a program.
        if ($contentMimeType === null || !$this->isText($contentMimeType)) {
            return $contentMimeType ?? self::DEFAULT_TYPE;
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $extensionMimeTypes = array_filter(
            $this->getTypesByExtension($extension),
            fn(string $type) => $this->isText($type) && !$this->isActive($type)
        );

        if (in_array($contentMimeType, $extensionMimeTypes, true)) {
            return $contentMimeType;
        }

        return reset($extensionMimeTypes) ?: $contentMimeType;
    }

    protected function isActive(string $type): bool
    {
        return preg_match(self::ACTIVE_TYPE_PATTERN, $type) === 1;
    }

    protected function isText(string $type): bool
    {
        return str_starts_with($type, 'text/') || in_array($type, ['application/json', 'application/csv'], true);
    }

    protected function getTypesByExtension(string $extension): array
    {
        return $extension === '' ? [] : $this->getMimeTypes()->getMimeTypes($extension);
    }

    private function getMimeTypes(): MimeTypes
    {
        return $this->mimeTypes ??= new MimeTypes();
    }

    private function getFileInfo(): \finfo
    {
        return $this->fileInfo ??= new \finfo(FILEINFO_MIME_TYPE);
    }
}
