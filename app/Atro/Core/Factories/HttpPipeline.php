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

namespace Atro\Core\Factories;

use Atro\Core\Middleware\ActionHistoryMiddleware;
use Atro\Core\Middleware\ApiValidationMiddleware;
use Atro\Core\Middleware\AuthMiddleware;
use Atro\Core\Middleware\CorsMiddleware;
use Atro\Core\Middleware\RateLimitMiddleware;
use Atro\Core\Middleware\ErrorHandlerMiddleware;
use Atro\Core\Middleware\NotFoundMiddleware;
use Atro\Core\ModuleManager\Manager as ModuleManager;
use Atro\Core\Routing\CachedRouter;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Laminas\Stratigility\MiddlewarePipe;
use Mezzio\Router\Middleware\DispatchMiddleware;
use Mezzio\Router\Middleware\RouteMiddleware;
use Psr\Container\ContainerInterface;

class HttpPipeline implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, string $requestedName, ?array $options = null): MiddlewarePipe
    {
        $router = new CachedRouter($container);

        $pipe = new MiddlewarePipe();
        $pipe->pipe(new CorsMiddleware($container));
        $pipe->pipe(new ErrorHandlerMiddleware());
        $pipe->pipe(new RouteMiddleware($router));
        $pipe->pipe(new RateLimitMiddleware($container));
        $pipe->pipe(new AuthMiddleware($container));
        $pipe->pipe($container->get(ActionHistoryMiddleware::class));

        $pipe->pipe($container->get(ApiValidationMiddleware::class));

        foreach ($this->collectModuleMiddlewares($container) as $middleware) {
            $pipe->pipe($middleware);
        }

        $pipe->pipe(new DispatchMiddleware());
        $pipe->pipe(new NotFoundMiddleware());

        return $pipe;
    }

    private function collectModuleMiddlewares(ContainerInterface $container): array
    {
        $middlewares = [];

        /** @var ModuleManager $moduleManager */
        $moduleManager = $container->get('moduleManager');

        foreach ($moduleManager->getModules() as $module) {
            foreach ($module->getMiddlewares() as $class) {
                $middlewares[] = $container->get($class);
            }
        }

        return $middlewares;
    }
}
