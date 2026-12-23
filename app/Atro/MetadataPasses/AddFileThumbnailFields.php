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

namespace Atro\MetadataPasses;

use Atro\Core\Metadata\CompilationContext;
use Atro\Core\Metadata\Interfaces\MetadataPassInterface;
use Atro\Entities\File;

final class AddFileThumbnailFields implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 1800;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->addFileThumbnailFields($metadata);
    }

    private function addFileThumbnailFields(array &$data): void
    {
        if (empty($data['app'])) {
            return;
        }

        foreach ($data['app']['thumbnailTypes'] ?? [] as $size => $params) {
            $field = File::prepareThumbnailUrlFieldName($size);

            if (empty($data['entityDefs']['File']['fields'][$field])) {
                $data['entityDefs']['File']['fields'][$field] = [
                    'type'                     => 'url',
                    'view'                     => 'views/file/fields/thumbnail',
                    'size'                     => $size,
                    'notStorable'              => true,
                    'readOnly'                 => true,
                    'layoutMassUpdateDisabled' => true,
                    'filterDisabled'           => true,
                    'importDisabled'           => true,
                    'openApiEnabled'           => true
                ];
            }
        }
    }
}
