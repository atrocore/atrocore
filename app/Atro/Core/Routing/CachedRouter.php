<?php

declare(strict_types=1);

namespace Atro\Core\Routing;

use Atro\Core\DataManager;
use FastRoute\DataGenerator\GroupCountBased as DataGenerator;
use FastRoute\Dispatcher;
use FastRoute\Dispatcher\GroupCountBased as GroupCountBasedDispatcher;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;
use Mezzio\Router\Exception\RuntimeException;
use Mezzio\Router\Route;
use Mezzio\Router\RouteResult;
use Mezzio\Router\RouterInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

class CachedRouter implements RouterInterface
{
    private const CACHE_NAME = 'http_router';

    private ?array $table = null;

    public function __construct(private readonly ContainerInterface $container)
    {
    }

    public function addRoute(Route $route): void
    {
        throw new RuntimeException('Routes are loaded from the compiled route table.');
    }

    public function generateUri(string $name, array $substitutions = [], array $options = []): string
    {
        throw new RuntimeException('URI generation is not supported by the compiled route table.');
    }

    public function match(Request $request): RouteResult
    {
        $table = $this->getTable();

        $method = $request->getMethod();
        $result = (new GroupCountBasedDispatcher($table['dispatch']))->dispatch($method, rawurldecode($request->getUri()->getPath()));

        if ($result[0] === Dispatcher::METHOD_NOT_ALLOWED) {
            return RouteResult::fromRouteFailure($result[1]);
        }

        if ($result[0] !== Dispatcher::FOUND) {
            return RouteResult::fromRouteFailure(Route::HTTP_METHOD_ANY);
        }

        $entry = $table['routes'][$result[1]];

        if (!in_array($method, $entry['methods'], true)) {
            return RouteResult::fromRouteFailure($this->getAllowedMethods($table, $entry['path']));
        }

        $route = new Route($entry['path'], $this->container->get($entry['handlerClass']), $entry['methods']);
        if (!empty($entry['options'])) {
            $route->setOptions($entry['options']);
        }

        return RouteResult::fromRoute($route, $result[2]);
    }

    private function getAllowedMethods(array $table, string $path): array
    {
        $methods = [];
        foreach ($table['routes'] as $entry) {
            if ($entry['path'] === $path) {
                $methods = array_merge($methods, $entry['methods']);
            }
        }

        return array_values(array_unique($methods));
    }

    private function getTable(): array
    {
        if ($this->table !== null) {
            return $this->table;
        }

        /** @var DataManager $dataManager */
        $dataManager = $this->container->get('dataManager');

        $table = $dataManager->getPhpCache(self::CACHE_NAME);
        if ($table === null) {
            $table = $this->buildTable();
            if ($dataManager->isCacheExist('routes')) {
                $dataManager->setPhpCache(self::CACHE_NAME, $table);
            }
        }

        return $this->table = $table;
    }

    private function buildTable(): array
    {
        $entries = $this->container->get(RouteCompiler::class)->getCompiledRoutes();

        usort($entries, function (array $a, array $b): int {
            $cmp = $this->pathSpecificity($b['path']) <=> $this->pathSpecificity($a['path']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return $this->routePriority($a) <=> $this->routePriority($b);
        });

        $collector = new RouteCollector(new Std(), new DataGenerator());
        $routes = [];
        $registered = [];

        foreach ($entries as $entry) {
            foreach ($entry['methods'] as $method) {
                if (isset($registered[$entry['path'] . '|' . $method])) {
                    continue 2;
                }
            }

            foreach ($entry['methods'] as $method) {
                $registered[$entry['path'] . '|' . $method] = true;
            }

            $options = [];
            if (!$entry['auth']) {
                $options['conditions'] = ['auth' => false];
            }
            if (!empty($entry['openapi'])) {
                $options['openapi'] = $entry['openapi'];
            }
            if (!empty($entry['entityName'])) {
                $options['entityName'] = $entry['entityName'];
            }
            if (!empty($entry['skipActionHistory'])) {
                $options['skipActionHistory'] = true;
            }
            if (isset($entry['rateLimit'])) {
                $options['rateLimit'] = $entry['rateLimit'];
            }

            $routes[] = [
                'path'         => $entry['path'],
                'methods'      => $entry['methods'],
                'handlerClass' => $entry['handlerClass'],
                'options'      => $options,
            ];

            $collector->addRoute($entry['methods'], $entry['path'], count($routes) - 1);
        }

        return ['dispatch' => $collector->getData(), 'routes' => $routes];
    }

    private function pathSpecificity(string $path): int
    {
        $score = 0;
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment !== '' && !str_starts_with($segment, '{')) {
                $score++;
            }
        }
        return $score;
    }

    private function routePriority(array $entry): int
    {
        return empty($entry['entityName']) ? 1 : 2;
    }
}
