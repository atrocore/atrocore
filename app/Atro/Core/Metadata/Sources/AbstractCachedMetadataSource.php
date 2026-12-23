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

namespace Atro\Core\Metadata\Sources;

use Atro\Core\Metadata\Sources\Interfaces\CachedMetadataSourceInterface;
use Atro\Core\Utils\Config;
use Doctrine\DBAL\Connection;

abstract class AbstractCachedMetadataSource implements CachedMetadataSourceInterface
{
    public function __construct(
        protected readonly Config $config,
        protected readonly Connection $dbal
    ) {
    }
}
