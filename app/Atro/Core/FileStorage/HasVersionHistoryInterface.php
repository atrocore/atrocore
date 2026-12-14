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

interface HasVersionHistoryInterface
{
    public function createFileVersion(File $file, string $versionId): bool;

    public function getFileVersionContents(File $version): string;

    public function deleteFileVersion(File $file, string $versionId): bool;
}
