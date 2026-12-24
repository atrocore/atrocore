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

namespace Atro\Core\Metadata;

use Atro\Core\Container;
use Atro\Core\Exceptions\Error;
use Atro\Core\Metadata\Sources\Interfaces\LiveMetadataSourceInterface;
use Atro\Core\Metadata\Sources\MetadataSourceLoader;
use Atro\Core\Templates\Repositories\ReferenceData;

class CompilationContext
{
    private array $config = [];
    private array $cachedSources = [];
    private array $liveSources = [];
    private array $files = [];

    public function __construct(
        private readonly Container $container,
        private readonly MetadataSourceLoader $sources
    ) {
    }

    public function getConfig(string $key, mixed $default = null): mixed
    {
        $config = $this->container->get('config');

        $this->config[$key] = $config->get($key);

        return $config->get($key, $default);
    }

    public function getSource(string $className): array
    {
        if (is_a($className, LiveMetadataSourceInterface::class, true)) {
            $live = $this->sources->getLive($className);
            $this->liveSources[$className] = $live['hash'];

            return $live['data'];
        }

        $cached = $this->sources->getCached($className);
        $this->cachedSources[$cached['name']] = true;

        return $cached['data'];
    }

    public function getReferenceData(string $entityName): array
    {
        $file = ReferenceData::DIR_PATH . "/{$entityName}.json";

        clearstatcache(true, $file);
        if (!is_file($file)) {
            $this->files[$file] = null;

            return [];
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            throw new Error("Cannot read reference data file $file.");
        }

        $this->files[$file] = hash('xxh3', $content);

        return json_decode($content, true) ?? [];
    }

    public function getDatabaseDriver(): string
    {
        return $this->container->get('config')->get('database')['driver'] ?? '';
    }

    public function isModuleInstalled(string $id): bool
    {
        return array_key_exists($id, $this->container->get('moduleManager')->getModules());
    }

    public function getInputs(): array
    {
        ksort($this->liveSources);
        ksort($this->files);

        return [
            'config'        => $this->config,
            'cachedSources' => array_keys($this->cachedSources),
            'liveSources'   => $this->liveSources,
            'files'         => $this->files,
        ];
    }

    public static function getFileHash(string $file): string|false|null
    {
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }

        return @hash_file('xxh3', $file);
    }
}
