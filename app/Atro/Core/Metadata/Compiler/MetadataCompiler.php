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

use Atro\Core\Container;
use Atro\Core\Exceptions\Error;
use Atro\Core\Metadata\CompilationContext;
use Atro\Core\Metadata\Interfaces\MetadataPassInterface;
use Atro\Core\Metadata\Sources\MetadataSourceLoader;

class MetadataCompiler
{
    private ?array $passes = null;

    public function __construct(private readonly Container $container)
    {
    }

    public function compile(array $data, ?MetadataSourceLoader $sources = null): array
    {
        $context = new CompilationContext($this->container, $sources ?? new MetadataSourceLoader($this->container));

        foreach ($this->getPasses() as $pass) {
            $pass->process($data, $context);
        }

        return [
            'hash'   => hash('xxh3', serialize($data)),
            'inputs' => $context->getInputs(),
            'data'   => $data,
        ];
    }

    private function getPasses(): array
    {
        if ($this->passes === null) {
            $this->passes = $this->createPasses();
        }

        return $this->passes;
    }

    private function getPassClasses(): array
    {
        $classes = $this->findPassClasses(CORE_PATH . '/Atro/', 'Atro');
        foreach ($this->container->get('moduleManager')->getModules() as $id => $module) {
            $classes = array_merge($classes, $this->findPassClasses($module->getAppPath(), $id));
        }

        return $classes;
    }

    private function findPassClasses(string $appPath, string $namespace): array
    {
        $dir = $appPath . 'MetadataPasses';
        if (!is_dir($dir)) {
            return [];
        }

        $classes = [];
        foreach (scandir($dir) as $file) {
            if (str_ends_with($file, '.php')) {
                $classes[] = $namespace . '\\MetadataPasses\\' . substr($file, 0, -4);
            }
        }

        return $classes;
    }

    private function createPasses(): array
    {
        $passes = [];
        foreach ($this->getPassClasses() as $className) {
            $pass = $this->createPass($className);
            $loadOrder = $pass::getLoadOrder();
            if (isset($passes[$loadOrder])) {
                throw new Error('Metadata passes ' . $passes[$loadOrder]::class . ' and ' . $pass::class . " have the same load order $loadOrder.");
            }

            $passes[$loadOrder] = $pass;
        }

        ksort($passes);

        return $passes;
    }

    private function createPass(string $className): MetadataPassInterface
    {
        if (!is_a($className, MetadataPassInterface::class, true)) {
            throw new Error("$className is not a metadata pass.");
        }

        return new $className();
    }
}
