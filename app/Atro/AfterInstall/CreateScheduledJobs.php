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

namespace Atro\AfterInstall;

use Atro\Core\ModuleManager\AfterInstallInterface;
use Atro\Core\Utils\Config;
use Espo\ORM\EntityManager;

/**
 * Creates the actions of the system and the scheduled jobs that execute them. Sending the anonymous error reports is
 * active when it is enabled in the config.
 */
class CreateScheduledJobs implements AfterInstallInterface
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly Config $config
    ) {
    }

    public static function getSortOrder(): int
    {
        return 20;
    }

    public function run(): void
    {
        $reportingEnabled = !empty($this->config->get('reportingEnabled'));

        $jobs = [
            [
                'name'       => 'Update system automatically',
                'subtype'    => 'ActionTypeComposerAutoUpdate',
                'isActive'   => false,
                'scheduling' => '0 0 * * SUN',
            ],
            [
                'name'       => 'Update currency exchange via ECB',
                'subtype'    => 'ActionTypeUpdateCurrencyExchangeViaEcb',
                'isActive'   => true,
                'scheduling' => '0 2 * * *',
            ],
            [
                'name'       => 'Clear deleted data',
                'subtype'    => 'ActionTypeClearEntities',
                'isActive'   => true,
                'scheduling' => '0 2 1 * *',
            ],
            [
                'name'       => 'Check system updates',
                'subtype'    => 'ActionTypeCheckUpdates',
                'isActive'   => true,
                'scheduling' => '0 2 * * *',
            ],
            [
                'name'       => 'Calculate script fields',
                'subtype'    => 'ActionTypeCalculateScriptFields',
                'isActive'   => true,
                'scheduling' => '0 3 * * *',
            ],
            [
                'name'       => 'Find matches',
                'subtype'    => 'ActionTypeFindMatches',
                'isActive'   => true,
                'scheduling' => '0 */2 * * *',
            ],
            [
                'name'       => 'Execute pending entity actions',
                'subtype'    => 'ActionTypeExecutePendingEntityActions',
                'isActive'   => true,
                'scheduling' => '* * * * *',
            ],
            [
                'name'       => 'Send anonymous error reports to AtroCore',
                'subtype'    => 'ActionTypeSendReports',
                'isActive'   => $reportingEnabled,
                'scheduling' => '*/15 * * * *',
            ],
        ];

        foreach ($jobs as $data) {
            $action = $this->entityManager->getRepository($data['subtype'])->get();
            $action->set([
                'name'     => $data['name'],
                'isActive' => $data['subtype'] !== 'ActionTypeSendReports' || $reportingEnabled,
            ]);
            $this->entityManager->saveEntity($action);

            $job = $this->entityManager->getRepository('ScheduledJob')->get();
            $job->set([
                'name'       => $data['name'],
                'actionId'   => $action->get('id'),
                'isActive'   => $data['isActive'],
                'scheduling' => $data['scheduling'],
            ]);
            $this->entityManager->saveEntity($job);
        }
    }
}
