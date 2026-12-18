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

namespace Atro\Listeners;

use Atro\Core\DataManager;
use Atro\Core\KeyValueStorages\StorageInterface;
use Atro\Core\Utils\Config;
use Doctrine\DBAL\Connection;

abstract class AbstractMetadataListener
{
    public function __construct(
        protected readonly Config $config,
        private readonly Connection $dbal,
        protected readonly DataManager $dataManager,
        protected readonly StorageInterface $memoryStorage
    ) {
    }

    protected function getConfig(): Config
    {
        return $this->config;
    }

    protected function getDataManager(): DataManager
    {
        return $this->dataManager;
    }

    protected function getMemoryStorage(): StorageInterface
    {
        return $this->memoryStorage;
    }

    protected function remember(string $cacheName, callable $loader): mixed
    {
        $data = $this->dataManager->getCacheData($cacheName);
        if ($data === null) {
            $data = $loader($this->dbal);
            if ($data !== null) {
                $this->dataManager->setCacheData($cacheName, $data);
            }
        }

        return $data;
    }
}
