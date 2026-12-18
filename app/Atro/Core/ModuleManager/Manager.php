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

namespace Atro\Core\ModuleManager;

use Atro\Core\Container;
use Laminas\ServiceManager\ServiceManager;

/**
 * Class Manager
 */
class Manager
{
    const FILE_PATH = 'data/modules.json';

    /**
     * @var array
     */
    private $modules = [];

    private ServiceManager $sm;

    /**
     * Prepare version
     *
     * @param string $version
     *
     * @return string
     */
    public static function prepareVersion(string $version): string
    {
        return str_replace('v', '', $version);
    }

    public function __construct(ServiceManager $sm)
    {
        $this->sm = $sm;
    }

    private function getContainer(): Container
    {
        return $this->sm->get('container');
    }

    /**
     * @return bool
     */
    public function isLoaded(): bool
    {
        foreach ($this->getModulesList() as $module) {
            if (!isset($this->modules[$module])) {
                return false;
            }
        }

        return true;
    }

    public static function getList(): array
    {
        $data = [];

        if (file_exists(self::FILE_PATH)) {
            $data = json_decode(file_get_contents(self::FILE_PATH), true);
        }

        return $data;
    }

    public function getModulesList(): array
    {
        return self::getList();
    }

    /**
     * Get modules
     *
     * @return AbstractModule[]
     */
    public function getModules(): array
    {
        foreach ($this->getModulesList() as $module) {
            if (!isset($this->modules[$module])) {
                $this->loadModule($module);
            }
        }

        return $this->modules;
    }

    public function getModule(string $id): ?AbstractModule
    {
        if (!isset($this->modules[$id])) {
            $this->loadModule($id);
        }

        return $this->modules[$id] ?? null;
    }

    /**
     * @param string $module
     */
    protected function loadModule(string $module): void
    {
        // prepare class name
        $className = "\\$module\\Module";
        if (is_a($className, AbstractModule::class, true)) {
            try {
                $path = (new \ReflectionClass($className))->getFileName();
            } catch (\Throwable $e) {
                $this->logError("Can't load $className");
                return;
            }

            $modulePath = '';
            while (empty($modulePath)) {
                $path = dirname($path);
                if (file_exists($path . "/composer.json")) {
                    $modulePath = $path . "/";
                }

                if ($path == '/') {
                    $this->logError("Can't find composer.json file for $className");
                    return;
                }
            }

            $this->modules[$module] = new $className($module, $modulePath, $this->getPackage($module), $this->sm);
        } else {
            $this->logError("Can't load $className. Class does not exist or does not extend " . AbstractModule::class . ".");
        }
    }

    private function logError(string $message): void
    {
        if (isset($GLOBALS['log'])) {
            $GLOBALS['log']->error("Module Manager ERROR: $message");
        }
    }

    private static ?array $lockPackages = null;

    private function getPackage(string $id): array
    {
        if (self::$lockPackages === null) {
            self::$lockPackages = [];
            if (file_exists('composer.lock')) {
                $data = json_decode(file_get_contents('composer.lock'), true);
                foreach ($data['packages'] ?? [] as $package) {
                    foreach (['atroId', 'treoId'] as $key) {
                        if (!empty($package['extra'][$key])) {
                            self::$lockPackages[$package['extra'][$key]] ??= $package;
                        }
                    }
                }
            }
        }

        return self::$lockPackages[$id] ?? [];
    }
}
