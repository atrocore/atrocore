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

namespace Atro\EntryPoints;

use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotFound;
use Atro\Entities\File;

class Sharing extends Download
{
    public static bool $authRequired = false;

    public function run()
    {
        if (empty($_GET['id'])) {
            throw new NotFound();
        }

        $sharing = $this->getEntityManager()->getRepository('Sharing')->get($_GET['id']);
        if (empty($sharing)) {
            throw new NotFound();
        }

        if (empty($sharing->get('active'))) {
            throw new NotFound();
        }

        /** @var File $file */
        $file = $sharing->get('file');
        if (empty($file)) {
            throw new NotFound();
        }

        if (!empty($sharing->get('validTill')) && $sharing->get('validTill') < (new \DateTime())->format('Y-m-d H:i:s')) {
            throw new Forbidden();
        }

        if (!empty($sharing->get('allowedUsage')) && (int)$sharing->get('used') >= $sharing->get('allowedUsage')) {
            throw new Forbidden();
        }

        $this->getEntityManager()->getRepository('Sharing')->incrementUsed($sharing->get('id'));

        $type = $_GET['type'] ?? null;
        if ($type === 'custom') {
            $this->sendConvertedImage($file, $_GET);
        }

        if (!empty($_GET['view']) && in_array($file->get('mimeType'), $this->getMetadata()->get(['app', 'typesWithWebPreview'], []))) {
            header('Content-Type: ' . $file->get('mimeType'));
            header('X-Content-Type-Options: nosniff');
            if ($file->get('mimeType') === 'image/svg+xml') {
                header('Content-Security-Policy: sandbox');
            }
            echo $file->getContents(); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
            exit;
        }

        $this->downloadByFileStream($file);
    }
}
