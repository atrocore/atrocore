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

abstract class AbstractModule
{
    /**
     * @var string
     */
    protected $id;

    /**
     * @var string
     */
    protected $path;

    /**
     * @var array
     */
    protected $package;

    protected ServiceManager $sm;
    protected Container $container;

    /**
     * Get module load order
     *
     * @return int
     */
    abstract public static function getLoadOrder(): int;

    /**
     * AbstractModule constructor.
     *
     * @param string    $id
     * @param string    $path
     * @param array     $package
     * @param Container $container
     */
    public function __construct(
        string $id,
        string $path,
        array $package,
        ServiceManager $sm
    ) {
        $this->id = $id;
        $this->path = $path;
        $this->package = $package;
        $this->sm = $sm;
        $this->container = $sm->get('container');
    }

    protected function getContainer(): Container
    {
        return $this->container;
    }

    public static function afterUpdate(): void
    {
    }

    public static function getConfigAdditionalData(): array
    {
        return [];
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Get client path
     *
     * @return string
     */
    public function getClientPath(): string
    {
        return $this->getPath() . 'client/';
    }

    /**
     * @return bool
     */
    public function isSystem(): bool
    {
        return false;
    }

    public function getConsoleCommands(): array
    {
        return [];
    }

    public function prepareApiDocs(array &$data, array $schemas): void
    {
    }

    /**
     * @return string
     */
    public function getComposerName(): string
    {
        return (!empty($this->package['name'])) ? (string)$this->package['name'] : "-";
    }

    /**
     * @return string
     */
    public function getName(): string
    {
        if (!empty($this->package['extra']['name']['default'])) {
            return (string)$this->package['extra']['name']['default'];
        }

        return "";
    }

    /**
     * @return string
     */
    public function getDescription(): string
    {
        if (!empty($this->package['extra']['description']['default'])) {
            return (string)$this->package['extra']['description']['default'];
        }

        return "";
    }

    /**
     * @return string
     */
    public function getVersion(): string
    {
        return (!empty($this->package['version'])) ? $this->package['version'] : "";
    }

    public function hasDocs(): bool
    {
        return file_exists($this->getPath() . 'docs/index.md');
    }

    /**
     * Load module services
     *
     * @return array
     */
    public function loadServices(): array
    {
        // prepare result
        $result = [];

        // prepare path
        $path = $this->getAppPath() . 'Services';

        if (is_dir($path)) {
            foreach (scandir($path) as $item) {
                if (preg_match_all('/^(.*)\.php$/', $item, $matches)) {
                    $result[$matches[1][0]] = "\\" . $this->id . "\\Services\\" . $matches[1][0];
                }
            }
        }

        return $result;
    }

    /**
     * Load module layouts
     *
     * @param string $scope
     * @param string $name
     * @param array  $data
     */
    public function loadLayouts(string $scope, string $name, array &$data)
    {
        // load layout class
        $layoutManager = $this->getContainer()->get('layoutManager');

        // prepare file path
        $filePath = $layoutManager->concatPath($this->getAppPath() . 'Resources/layouts', $scope);
        $fileFullPath = $layoutManager->concatPath($filePath, $name . '.json');

        if (file_exists($fileFullPath)) {
            // get file data
            $fileData = file_get_contents($fileFullPath);

            // prepare data
            $data = array_merge_recursive($data, json_decode($fileData, true));
        }
    }

    /**
     * Load module listeners
     *
     * @param array $listeners
     */
    public function loadListeners(array &$listeners)
    {
        // prepare path
        $dirPath = $this->getAppPath() . 'Listeners';

        if (file_exists($dirPath) && is_dir($dirPath)) {
            foreach (scandir($dirPath) as $file) {
                if (!in_array($file, ['.', '..'])) {
                    // prepare name
                    $name = str_replace(".php", "", $file);

                    // push
                    $listeners[$name][] = "\\" . $this->id . "\\Listeners\\" . $name;
                }
            }
        }
    }

    /** @return string[] */
    public function getMiddlewares(): array
    {
        return [];
    }

    /**
     * @return array<class-string, string[]> handler FQCN => entity names excluded from its routes
     */
    public function getEntityTypeHandlerExcludes(): array
    {
        return [];
    }

    /**
     * @param string[] $classes handlers of core and previously loaded modules; may be appended, removed or replaced
     */
    public function registerHandlerClasses(array &$classes): void
    {
        $dir = $this->getAppPath() . 'Handlers';

        if (!is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative  = substr($file->getPathname(), strlen($dir) + 1, -4);
            $classes[] = $this->id . '\\Handlers\\' . str_replace('/', '\\', $relative);
        }
    }

    /**
     * On module load
     */
    public function onLoad()
    {
    }

    /**
     * @return string
     */
    public function getAppPath(): string
    {
        return $this->getPath() . 'app/';
    }
}
