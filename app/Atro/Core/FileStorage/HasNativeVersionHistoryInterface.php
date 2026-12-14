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

use Atro\Entities\File;

interface HasNativeVersionHistoryInterface
{
    /**
     * @return array<int, array{id: string, name: string, createdAt: ?string}>
     */
    public function getFileVersions(File $file): array;

    public function getFileVersionContents(File $file, string $versionId): string;

    public function createVersion(File $file): bool;

    public function populateFileVersion(File $file, string $versionId): void;
}
