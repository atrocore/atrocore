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

use Atro\Entities\Job;

class ResolveLinks extends AbstractJob implements JobInterface
{
    private const PAGE_SIZE = 500;

    public function run(Job $job): void
    {
        $linkResolutionId = $job->getPayload()['linkResolutionId'] ?? null;
        if (empty($linkResolutionId)) {
            return;
        }

        $service    = $this->getServiceFactory()->create('LinkResolution');
        $repository = $this->getEntityManager()->getRepository('LinkResolution');

        $definition = $service->getDefinition($linkResolutionId);
        if (empty($definition)) {
            return;
        }

        $offset = 0;
        $count  = 0;
        while (!empty($ids = $repository->getContributorIdsPage($definition, $offset, self::PAGE_SIZE))) {
            $count  += $service->resolveRecords($definition, $ids);
            $offset += self::PAGE_SIZE;

            if (count($ids) < self::PAGE_SIZE) {
                break;
            }
        }

        $job->set('message', sprintf($this->translate('linksResolved', 'labels', 'LinkResolution') . ': %s', $count));
    }
}
