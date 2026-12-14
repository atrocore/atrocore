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

namespace Atro\Core\Services\Interfaces;

interface MassActionsInterface
{
    public function massUpdate($data, array $params);

    public function massUpdateEntity(string $id, \stdClass $input): bool;

    public function massRestore(array $params);

    public function massRemove(array $params);
}
