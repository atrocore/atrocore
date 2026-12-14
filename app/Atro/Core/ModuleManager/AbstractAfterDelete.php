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

namespace Atro\Core\ModuleManager;

use Atro\Core\Utils\Config;
use Doctrine\DBAL\Connection;

/**
 * Runs from a copy in `data/module-manager-events/` after the module code is gone, so it must not use any module class.
 */
abstract class AbstractAfterDelete
{
    final public function __construct(
        protected readonly Connection $connection,
        protected readonly Config $config
    ) {
    }

    abstract public static function getSortOrder(): int;

    abstract public function run(): void;
}
