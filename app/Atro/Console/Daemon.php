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

namespace Atro\Console;

use Atro\Core\Application;
use Atro\Core\JobManager;
use Atro\Core\PseudoTransactionManager;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\IdGenerator;
use Atro\Services\SoftwarePackage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\EntityManager;

/**
 * Class Daemon
 */
class Daemon extends AbstractConsole
{
    /**
     * @var bool
     */
    public static $isHidden = true;

    /**
     * @inheritDoc
     */
    public static function getDescription(): string
    {
        return '';
    }

    /**
     * @inheritDoc
     */
    public function run(array $data): void
    {
        if ($data['name'] === 'job-manager') {
            $this->jobManagerDaemon($data['id']);
            return;
        }

        $method = $data['name'] . 'Daemon';
        if (method_exists($this, $method)) {
            $this->$method($data['id']);
        }
    }

    protected function composerDaemon(string $id): void
    {
        while (true) {
            if (file_exists(Cron::DAEMON_KILLER)) {
                break;
            }
            $log = Application::COMPOSER_LOG_FILE;

            // delete check-up file
            if (file_exists(SoftwarePackage::CHECK_UP_FILE)) {
                unlink(SoftwarePackage::CHECK_UP_FILE);
            }

            if (file_exists($log)) {
                $logFileContents = file_get_contents($log);
                $fileData        = explode(" || ", $logFileContents);

                if (!isset($fileData[0]) || !isset($fileData[1])) {
                    $GLOBALS['log']->error('Composer update log failed: wrong log file data' . $logFileContents);
                    // remove log file
                    unlink($log);
                    continue;
                }

                $command = $fileData[0];
                $userId  = $fileData[1];

                $conn = $this->getConnection();

                $userData = null;
                try {
                    $userData = $conn->createQueryBuilder()
                        ->select('id')
                        ->from($conn->quoteIdentifier('user'))
                        ->where('id=:id')
                        ->setParameter('id', $userId)
                        ->fetchAssociative();
                } catch (\Throwable $e) {
                    $GLOBALS['log']->error('Composer update log failed: ' . $e->getMessage());
                }

                // skip if no such user
                if (empty($userData['id'])) {
                    // remove log file
                    unlink($log);
                    continue;
                }

                // cleanup
                file_put_contents($log, '');

                exec($this->getPhpBin() . " atrocore-installer.phar self-update 2>/dev/null", $output, $exitCode);
                if (empty($exitCode)) {
                    exec($this->getPhpBin() . " atrocore-installer.phar $command >> $log 2>&1", $output, $exitCode);
                } else {
                    file_put_contents($log, "Failed! The new version of the composer can't be copied.");
                }

                $contents = @file_get_contents($log);
                if (!is_string($contents)) {
                    $contents = 'Failed! Composer log file does not exist. Try to update via CLI to understand the reason of the error.';
                }

                /**
                 * Create Composer Note
                 */
                try {
                    $conn->createQueryBuilder()
                        ->insert($conn->quoteIdentifier('note'))
                        ->setValue('id', ':id')
                        ->setValue('type', ':type')
                        ->setValue('parent_type', ':parentType')
                        ->setValue('data', ':data')
                        ->setValue('created_by_id', ':createdById')
                        ->setValue('created_at', ':date')
                        ->setValue('modified_at', ':date')
                        ->setParameter('id', IdGenerator::uuid())
                        ->setParameter('type', 'composerUpdate')
                        ->setParameter('parentType', 'SoftwarePackage')
                        ->setParameter('data', json_encode([
                            'status' => ($exitCode == 0) ? 0 : 1,
                            'output' => $contents
                        ]))
                        ->setParameter('createdById', $userData['id'])
                        ->setParameter('date', (new \DateTime())->format('Y-m-d H:i:s'))
                        ->executeQuery();
                } catch (\Throwable $e) {
                    $GLOBALS['log']->error('Composer update log failed: ' . $e->getMessage());
                }

                // remove log file
                if (file_exists($log)) {
                    unlink($log);
                }

                break;
            }

            sleep(1);
        }
    }

    protected function ptDaemon(string $id): void
    {
        while (true) {
            if (file_exists(Cron::DAEMON_KILLER) || file_exists(Application::COMPOSER_LOG_FILE)) {
                break;
            }

            if (PseudoTransactionManager::hasJobs()) {
                exec($this->getPhpBin() . " console.php pt --run");
            }

            sleep(1);
        }
    }

    protected function jobManagerDaemon(string $id): void
    {
        while (true) {
            if (file_exists(Cron::DAEMON_KILLER) || file_exists(Application::COMPOSER_LOG_FILE)) {
                break;
            }

            if (file_exists(JobManager::QUEUE_FILE) && !file_exists(JobManager::PAUSE_FILE)) {
                $config       = Config::load();
                $workersCount = $config['maxConcurrentWorkers'] ?? 6;
                if ($workersCount < 4) {
                    $workersCount = 4;
                } elseif ($workersCount > 50) {
                    $workersCount = 50;
                }

                $runningJobIds   = $this->getRunningJobIds($id);
                $numberOfWorkers = count($runningJobIds);

                if ($numberOfWorkers < $workersCount) {
                    $qb = $this->getConnection()->createQueryBuilder()
                        ->select('id, name, priority, execute_time')
                        ->from($this->getConnection()->quoteIdentifier('job'))
                        ->where('deleted=:false')
                        ->andWhere('status=:pendingStatus')
                        ->andWhere('type IS NOT NULL')
                        ->andWhere('execute_time <= :executeTime')
                        ->addOrderBy('priority', 'DESC')
                        ->addOrderBy('execute_time', 'ASC')
                        ->setParameter('false', false, ParameterType::BOOLEAN)
                        ->setParameter('pendingStatus', 'Pending')
                        ->setParameter('executeTime', (new \DateTime())->format('Y-m-d H:i:s'))
                        ->setFirstResult(0)
                        ->setMaxResults($workersCount - $numberOfWorkers);

                    if (!empty($runningJobIds)) {
                        $qb
                            ->andWhere('id NOT IN (:runningJobIds)')
                            ->setParameter('runningJobIds', $runningJobIds, Connection::PARAM_STR_ARRAY);
                    }

                    $jobs = $qb->fetchAllAssociative();

                    if (empty($jobs[0])) {
                        if (file_exists(JobManager::QUEUE_FILE)) {
                            unlink(JobManager::QUEUE_FILE);
                        }
                    } else {
                        foreach ($jobs as $job) {
                            exec($this->getPhpBin() . " console.php job {$id}_{$job['id']} --run >/dev/null 2>&1 &");
                        }
                    }
                }
            }

            sleep(1);
        }
    }

    protected function getRunningJobIds(string $daemonId): array
    {
        exec('ps ax | grep console.php', $processes);

        $pattern = '/' . preg_quote($this->getPhpBin() . " console.php job {$daemonId}_", '/') . '(\S+)/';

        $jobIds = [];
        foreach ($processes as $process) {
            if (preg_match($pattern, $process, $matches)) {
                $jobIds[] = $matches[1];
            }
        }

        return $jobIds;
    }

    protected function getEntityManager(): EntityManager
    {
        return $this->getContainer()->get('entityManager');
    }

    protected function getConnection(): Connection
    {
        return $this->getContainer()->get('connection');
    }
}