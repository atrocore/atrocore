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

namespace Atro\Jobs;

use Atro\Core\PendingEntityActionManager;
use Atro\Entities\Job;

/**
 * Executes the pending steps of the Job not executed yet by an access to their records.
 */
class PendingEntityAction extends AbstractJob implements JobInterface
{
    public function run(Job $job): void
    {
        $this->getContainer()->get(PendingEntityActionManager::class)->runForJob($job->get('id'));
    }
}
