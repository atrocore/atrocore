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

class CalculateScriptFieldsForEntities extends AbstractJob implements JobInterface
{
    public function run(Job $job): void
    {
        $modifiedSince = $this->getEntityManager()->getRepository('Job')->getLastSuccessfulStart('CalculateScriptFieldsForEntities');

        foreach ($this->getMetadata()->get('scopes') as $entityName => $scopeDefs) {

            if (empty($scopeDefs['type']) || $scopeDefs['type'] === 'ReferenceData') {
                continue;
            }

            $offset = 0;
            $afterId = '';
            $limit = (int)$this->getConfig()->get('massUpdateMaxChunkSizeFor' . ucfirst($entityName));
            if (empty($limit)) {
                $limit = $this->getConfig()->get('massUpdateMaxChunkSize', 3000);
            }

            while (true) {
                $ids = $this->getEntityManager()->getRepository($entityName)->getIdsForScriptFieldsCalculation($modifiedSince, $afterId, $limit);

                if (empty($ids)) {
                    break;
                }

                $last = $offset + count($ids);
                $jobEntity = $this->getEntityManager()->getEntity('Job');
                $jobEntity->set([
                    'name'     => "Calculate script fields of $entityName ($offset - $last)",
                    'type'     => 'CalculateScriptFieldsForEntity',
                    'priority' => 20,
                    'payload'  => [
                        'scope' => $entityName,
                        'ids'   => $ids,
                    ]
                ]);
                $this->getEntityManager()->saveEntity($jobEntity);
                $offset = $last;
                $afterId = end($ids);
            }
        }
    }
}
