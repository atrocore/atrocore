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

namespace Atro\Core\Metadata\Sources;

use Atro\Core\Container;
use Atro\Core\Metadata\Sources\Interfaces\CachedMetadataSourceInterface;
use Atro\Core\Metadata\Sources\Interfaces\LiveMetadataSourceInterface;

final class MetadataSourceLoader
{
    private array $cached = [];
    private array $live = [];

    public function __construct(private readonly Container $container)
    {
    }

    public function getCached(string $className): array
    {
        if (!array_key_exists($className, $this->cached)) {
            $this->cached[$className] = $this->loadCached($this->createCached($className));
        }

        return $this->cached[$className];
    }

    public function getLive(string $className): array
    {
        if (!array_key_exists($className, $this->live)) {
            $data = $this->createLive($className)->load();
            $this->live[$className] = ['data' => $data, 'hash' => hash('xxh3', serialize($data))];
        }

        return $this->live[$className];
    }

    private function loadCached(CachedMetadataSourceInterface $source): array
    {
        $name = $source->getName();
        $dataManager = $this->container->get('dataManager');

        $data = $dataManager->getCacheData($name);
        if (!is_array($data)) {
            $data = $source->load();
            $dataManager->setCacheData($name, $data);
        }

        $this->container->get('memoryStorage')->set($name, $data);

        return ['name' => $name, 'data' => $data];
    }

    private function createCached(string $className): CachedMetadataSourceInterface
    {
        if (!is_a($className, CachedMetadataSourceInterface::class, true)) {
            throw new \InvalidArgumentException("Metadata source $className must implement CachedMetadataSourceInterface or LiveMetadataSourceInterface.");
        }

        return new $className($this->container->get('config'), $this->container->get('dbal'));
    }

    private function createLive(string $className): LiveMetadataSourceInterface
    {
        return new $className();
    }
}
