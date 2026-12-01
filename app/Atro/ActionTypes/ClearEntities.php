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

namespace Atro\ActionTypes;

use Atro\Core\ActionTypes\AbstractJobAction;

/**
 * Permanently deletes the deleted records and the outdated system data.
 */
class ClearEntities extends AbstractJobAction
{
    protected function getJobType(): string
    {
        return 'ClearEntities';
    }
}
