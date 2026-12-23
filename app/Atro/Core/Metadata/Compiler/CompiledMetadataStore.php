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

namespace Atro\Core\Metadata\Compiler;

use Atro\Core\Application;
use Atro\Core\DataManager;
use Atro\Core\Metadata\CompilationContext;
use Atro\Core\Metadata\Sources\Interfaces\LiveMetadataSourceInterface;
use Atro\Core\Metadata\Sources\MetadataSourceLoader;
use Atro\Core\Utils\Config;

class CompiledMetadataStore
{
    public const CACHE_NAME = 'metadata';

    public function __construct(
        private readonly DataManager $dataManager,
        private readonly Config $config
    ) {
    }

    public function load(MetadataSourceLoader $sources): ?array
    {
        if (!$this->dataManager->isUseCache(self::CACHE_NAME)) {
            return null;
        }

        $compiled = $this->dataManager->getPhpCache(self::CACHE_NAME);
        if ($compiled === null || !$this->isFresh($compiled['inputs'] ?? [], $sources)) {
            return null;
        }

        return $compiled;
    }

    public function save(array $compiled, MetadataSourceLoader $sources): bool
    {
        if (Application::isSystemUpdating() || !$this->dataManager->canWriteCache(self::CACHE_NAME) || !$this->isFresh($compiled['inputs'], $sources)) {
            return false;
        }

        $this->dataManager->setPhpCache(self::CACHE_NAME, $compiled);

        return true;
    }

    public function exists(): bool
    {
        return $this->dataManager->isPhpCacheExist(self::CACHE_NAME);
    }

    private function isFresh(array $inputs, MetadataSourceLoader $sources): bool
    {
        foreach ($inputs['config'] ?? [] as $key => $value) {
            if ($this->config->get($key) != $value) {
                return false;
            }
        }

        foreach ($inputs['cachedSources'] ?? [] as $name) {
            if (!$this->dataManager->isCacheExist($name)) {
                return false;
            }
        }

        foreach ($inputs['files'] ?? [] as $file => $hash) {
            if (CompilationContext::getFileHash($file) !== $hash) {
                return false;
            }
        }

        foreach ($inputs['liveSources'] ?? [] as $className => $hash) {
            if (!is_a($className, LiveMetadataSourceInterface::class, true) || $sources->getLive($className)['hash'] !== $hash) {
                return false;
            }
        }

        return true;
    }
}
