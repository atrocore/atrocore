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

namespace Atro\Core\Templates\Repositories;

use Atro\Core\Utils\Util;

class Archive extends Base
{
    public function hasDeletedRecordsToClear(): bool
    {
        if (empty($this->seed)) {
            return false;
        }

        return !empty($this->getMetadata()->get(['scopes', $this->entityName, 'autoDeleteAfterDays']));
    }

    public function clearDeletedRecords(): void
    {
        if (empty($this->seed)) {
            return;
        }

        $autoDeleteAfterDays = (int)$this->getMetadata()->get(['scopes', $this->entityName, 'autoDeleteAfterDays']);
        if (empty($autoDeleteAfterDays) || $autoDeleteAfterDays < 1) {
            return;
        }

        $this->getDbal()->createQueryBuilder()
            ->delete(Util::toUnderScore(lcfirst($this->entityName)))
            ->where('created_at < :date')
            ->setParameter('date', (new \DateTime())->modify("-$autoDeleteAfterDays days")->format('Y-m-d H:i:s'))
            ->executeQuery();
    }
}
