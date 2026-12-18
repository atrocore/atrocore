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

namespace Atro\Core;

use Atro\Core\KeyValueStorages\StorageInterface;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\Util;
use Atro\Core\ModuleManager\Manager as ModuleManager;
use Atro\Core\Utils\Database\Schema\Schema;
use Atro\Core\Utils\Metadata;

class DataManager
{
    public const CACHE_DIR_PATH = 'data/cache';

    public const PUBLIC_DATA_FILE_PATH = 'public/data/publicData.json';

    private Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    public static function pushPublicData(string $key, $value): void
    {
        if (file_exists(self::PUBLIC_DATA_FILE_PATH)) {
            $result = json_decode(file_get_contents(self::PUBLIC_DATA_FILE_PATH), true);
        }

        if (empty($result) || !is_array($result)) {
            $result = [];
        }

        file_put_contents(self::PUBLIC_DATA_FILE_PATH, json_encode(array_merge($result, [$key => $value])));
    }

    public static function getPublicData(string $key)
    {
        if (file_exists(self::PUBLIC_DATA_FILE_PATH)) {
            $result = json_decode(file_get_contents(self::PUBLIC_DATA_FILE_PATH), true);
        }

        if (empty($result) || !is_array($result) || empty($result[$key])) {
            return null;
        }

        return $result[$key];
    }

    public static function createCacheDir(): void
    {
        if (!file_exists(self::CACHE_DIR_PATH)) {
            @mkdir(self::CACHE_DIR_PATH, 0777, true);
        }
    }

    public function isCacheExist(string $name): bool
    {
        return file_exists(self::CACHE_DIR_PATH . "/{$name}.json");
    }

    public function setCacheData(string $name, $data): bool
    {
        if (!$this->isUseCache($name)) {
            return false;
        }

        if (!$this->getModuleManager()->isLoaded()) {
            return false;
        }

        $cacheTimestamp = $this->getConfig()->get('cacheTimestamp');
        if (empty($cacheTimestamp)) {
            $cacheTimestamp = time();
            $this->getConfig()->set('cacheTimestamp', $cacheTimestamp);
            $this->getConfig()->save();
        }

        $timeDiff = time() - $cacheTimestamp;
        if ($timeDiff < 10) {
            return false;
        }

        self::createCacheDir();
        $content = json_encode($data);
        file_put_contents(self::CACHE_DIR_PATH . "/{$name}.json", $content);
        $this->recordCacheUse($name, hash('xxh3', $content), true);

        return true;
    }

    public function getPhpCache(string $name): ?array
    {
        $file = self::CACHE_DIR_PATH . "/{$name}.php";
        if (!is_file($file)) {
            return null;
        }

        $data = @include $file;

        return is_array($data) ? $data : null;
    }

    public function setPhpCache(string $name, array $data, ?string $removePrefix = null): void
    {
        self::createCacheDir();

        if ($removePrefix !== null) {
            foreach (glob(self::CACHE_DIR_PATH . "/{$removePrefix}*.php") ?: [] as $old) {
                @unlink($old);
            }
        }

        $file = self::CACHE_DIR_PATH . "/{$name}.php";
        $tmp = $file . '.' . getmypid() . '.tmp';

        if (@file_put_contents($tmp, '<?php return ' . var_export($data, true) . ';') === false) {
            return;
        }

        @chmod($tmp, 0666);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return;
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    public function removeCacheData(string $name): void
    {
        unlink(self::CACHE_DIR_PATH . "/{$name}.json");
    }

    public function isUseCache(string $name): bool
    {
        // for iso codes like es_CL or syr_SY
        if (preg_match('/^[a-z]{2}_[A-Z]{2}$/', $name) || preg_match('/^[a-z]{3}_[A-Z]{2}$/', $name)) {
            return true;
        }

        if (str_starts_with($name, 'role_acl_')) {
            return true;
        }

        if (str_starts_with($name, 'cron_')) {
            return true;
        }

        if ($name === 'routes') {
            return true;
        }

        // for translations
        if (str_starts_with($name, 'locale_')) {
            return true;
        }

        if (php_sapi_name() === 'cli') {
            return false;
        }

        return $this->getConfig()->get('useCache', false);
    }

    private ?array $recordedCaches = null;

    private array $cacheHashes = [];

    public function startRecording(): void
    {
        $this->recordedCaches = [];
    }

    public function stopRecording(): ?array
    {
        $recorded = $this->recordedCaches ?? [];
        $this->recordedCaches = null;

        foreach ($recorded as $hash) {
            if (!is_string($hash)) {
                return null;
            }
        }

        return $recorded;
    }

    public function getCacheFingerprint(string $name): ?string
    {
        $hash = @hash_file('xxh3', self::CACHE_DIR_PATH . "/{$name}.json");

        return $hash === false ? null : $hash;
    }

    private function recordCacheUse(string $name, string|bool|null $hash, bool $isWrite): void
    {
        if ($this->recordedCaches === null) {
            return;
        }

        if (!array_key_exists($name, $this->recordedCaches) || ($isWrite && $this->recordedCaches[$name] === null)) {
            $this->recordedCaches[$name] = $hash;
            return;
        }

        if ($this->recordedCaches[$name] !== $hash) {
            $this->recordedCaches[$name] = false;
        }
    }

    public function isCacheWritable(string $name): bool
    {
        return $this->isUseCache($name) && $this->getModuleManager()->isLoaded();
    }

    public function getCacheData(string $name, $isArray = true)
    {
        if (!$this->isUseCache($name) || !$this->isCacheExist($name)) {
            $this->recordCacheUse($name, null, false);

            return null;
        }

        if (!$this->getMemoryStorage()->has($name)) {
            $content = (string)file_get_contents(self::CACHE_DIR_PATH . "/{$name}.json");
            $this->cacheHashes[$name] = hash('xxh3', $content);
            $this->getMemoryStorage()->set($name, @json_decode($content, $isArray));
        }

        $this->recordCacheUse($name, $this->cacheHashes[$name] ?? false, false);

        return $this->getMemoryStorage()->get($name);
    }

    public function rebuild(): bool
    {
        $result = $this->clearCache();

        $result &= $this->rebuildMetadata();

        $result &= $this->rebuildDatabase();

        return $result;
    }

    public function clearCache(bool $silent = false): bool
    {
        try {
            Util::removeDir(self::CACHE_DIR_PATH);
            self::createCacheDir();

            $this->getConfig()->clearCache();
            $this->getConfig()->remove('cacheTimestamp');
            $this->getConfig()->save();

            if (!$silent) {
                self::pushPublicData('dataTimestamp', (new \DateTime())->getTimestamp());
            }
        } catch (\Throwable $e) {
            $GLOBALS['log']->error('Cache clearing failed: ' . $e->getMessage());
        }

        return true;
    }

    public function rebuildDatabase(): bool
    {
        try {
            $result = $this->getSchema()->rebuild();
        } catch (\Exception $e) {
            $result = false;
            $GLOBALS['log']->error('Fault to rebuild database schema' . '. Details: ' . $e->getMessage());
        }

        if ($result != true) {
            throw new Exceptions\Error("Error while rebuilding database. See log file for details.");
        }

        self::pushPublicData('isNeedToRebuildDatabase', false);

        return $result;
    }

    public function getSchemaDiff(): array
    {
        $queries = $this->getSchema()->getDiffQueries();

        if (empty($queries) && !empty(self::getPublicData('isNeedToRebuildDatabase'))) {
            self::pushPublicData('isNeedToRebuildDatabase', false);
        }

        return $queries;
    }

    public function rebuildMetadata(): bool
    {
        /** @var Metadata $metadata */
        $metadata = $this->container->get('metadata');
        $metadata->init(true);

        $ormData = $this->container->get('ormConverter')->process();

        return !empty($ormData);
    }

    protected function getConfig(): Config
    {
        return $this->container->get('config');
    }

    private function getModuleManager(): ModuleManager
    {
        return $this->container->get('moduleManager');
    }

    public function getMemoryStorage(): StorageInterface
    {
        return $this->container->get('memoryStorage');
    }

    public function getSchema(): Schema
    {
        return $this->container->get('schema');
    }
}
