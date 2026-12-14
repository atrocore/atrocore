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

namespace Atro\Core\Middleware;

use Atro\Core\Routing\EntityTypeHandlerRegistry;
use Atro\Core\Utils\Metadata;
use Mezzio\Router\RouteResult;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class EntityTypeDispatchMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly EntityTypeHandlerRegistry $registry,
        private readonly Metadata                  $metadata,
        private readonly ContainerInterface        $container,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        /** @var RouteResult|null $routeResult */
        $routeResult = $request->getAttribute(RouteResult::class);

        if (!$routeResult || $routeResult->isFailure()) {
            return $handler->handle($request);
        }

        $params     = $routeResult->getMatchedParams();
        $entityName = ucfirst((string) ($params['controller'] ?? $params['entityName'] ?? ''));

        if ($entityName === '') {
            return $handler->handle($request);
        }

        if (!$this->metadata->get(['scopes', $entityName, 'entity'])) {
            return $handler->handle($request);
        }

        $entityType = (string) $this->metadata->get(['scopes', $entityName, 'type'], 'Base');

        $handlerClass = $this->registry->findHandlerClass($request, $entityType, $entityName);

        if ($handlerClass === null) {
            return $handler->handle($request);
        }

        $request = $request->withAttribute('entityName', $entityName);

        /** @var MiddlewareInterface $entityTypeHandler */
        $entityTypeHandler = $this->container->get($handlerClass);

        return $entityTypeHandler->process($request, $handler);
    }
}
