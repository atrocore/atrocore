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

namespace Atro\Core\Routing;

use Atro\Core\DataManager;
use Atro\Core\Exceptions\Error;
use Atro\Core\EntityTypeHandlers\CreateHandler;
use Atro\Core\EntityTypeHandlers\DeleteHandler;
use Atro\Core\EntityTypeHandlers\ListKanbanHandler;
use Atro\Core\EntityTypeHandlers\UpdateHandler;
use Atro\Core\ModuleManager\Manager as ModuleManager;
use Atro\Core\OpenApiGenerator;
use Atro\Core\Utils\Metadata;

/**
 * Compiles the full list of PSR-15 handler routes for both direct handlers and
 * EntityTypeHandler-expanded routes (one concrete route per entity × handler combination).
 *
 * Each compiled entry contains:
 *   - path          full route path including /api prefix
 *   - methods       HTTP methods (uppercase)
 *   - handlerClass  FQCN of the PSR-15 handler
 *   - auth          whether the route requires authentication
 *   - openapi       resolved OpenAPI operation object (tags, summary, parameters, responses, …)
 *   - schemaEntities list of entity names whose component schemas must be built in the docs
 *
 * Results are cached to data/cache/routes.json when useCache is enabled.
 */
class RouteCompiler
{
    private const CACHE_KEY = 'routes';

    public function __construct(
        private readonly DataManager     $dataManager,
        private readonly Metadata        $metadata,
        private readonly HandlerRegistry $handlerRegistry,
        private readonly ModuleManager   $moduleManager,
    ) {
    }

    /** @return array<array{path:string,methods:string[],handlerClass:string,auth:bool,openapi:array,schemaEntities:string[]}> */
    public function getCompiledRoutes(): array
    {
        $cached = $this->dataManager->getCacheData(self::CACHE_KEY);
        if ($cached !== null) {
            return $cached;
        }

        $routes = $this->compile();

        $this->dataManager->setCacheData(self::CACHE_KEY, $routes);

        return $routes;
    }

    public function findOperationIdCollision(string $entityName): ?string
    {
        $existing = [];
        foreach ($this->getCompiledRoutes() as $route) {
            if (!empty($route['openapi']['operationId'])) {
                $existing[$route['openapi']['operationId']] = true;
            }
        }

        foreach ($this->collectEntityTypeHandlerEntries() as $entry) {
            $operationId = $entry['route']->getOperationId($entityName);
            if (isset($existing[$operationId])) {
                return $operationId;
            }
        }

        return null;
    }

    private function compile(): array
    {
        $routes = array_merge(
            $this->compileEntityTypeHandlerRoutes(),
            $this->compileDirectHandlerRoutes(),
        );

        $this->validateOperationIds($routes);

        // More specific paths (more static segments) must be registered first in FastRoute
        usort($routes, fn($a, $b) => $this->pathSpecificity($b['path']) <=> $this->pathSpecificity($a['path']));

        return $routes;
    }

    /**
     * Ensures that each operation in the docs has its own operationId. Routes with the same path and method are
     * one operation: a module handler shadows the route of an earlier module or the core. A route with several
     * HTTP methods is several operations, so it cannot have a single operationId.
     */
    private function validateOperationIds(array $routes): void
    {
        $operations = [];
        $owners     = [];

        foreach ($routes as $route) {
            if (empty($route['openapi'])) {
                continue;
            }

            $operationId = $route['openapi']['operationId'];
            foreach ($route['methods'] as $method) {
                $operationKey = $method . ' ' . $route['path'];
                if (isset($operations[$operationKey])) {
                    continue;
                }
                $operations[$operationKey] = true;

                $owner = "$operationKey ({$route['handlerClass']})";
                if (isset($owners[$operationId])) {
                    throw new Error(sprintf(
                        "Duplicate OpenAPI operationId '%s': %s and %s. Set a unique 'operationId' in #[Route].",
                        $operationId,
                        $owners[$operationId],
                        $owner
                    ));
                }
                $owners[$operationId] = $owner;
            }
        }
    }

    private function compileEntityTypeHandlerRoutes(): array
    {
        $handlerEntries  = $this->collectEntityTypeHandlerEntries();
        $moduleExcludes  = $this->collectModuleEntityTypeExcludes();
        $routes          = [];

        foreach ($this->metadata->get(['entityDefs'], []) as $entityName => $data) {
            $scopeData = $this->metadata->get(['scopes', $entityName], []);

            if (empty($data['fields']) || empty($scopeData['entity'])) {
                continue;
            }

            $entityType = (string) ($scopeData['type'] ?? 'Base');

            foreach ($handlerEntries as $entry) {
                if (!in_array($entityType, $entry['types'], true)) {
                    continue;
                }

                $excludeEntities = array_merge(
                    $entry['excludeEntities'],
                    $moduleExcludes[$entry['class']] ?? []
                );

                if (in_array($entityName, $excludeEntities, true)) {
                    continue;
                }

                foreach ($entry['requires'] as $key) {
                    if (empty($scopeData[$key])) {
                        continue 2;
                    }
                }

                foreach ($entry['requiresAbsent'] as $key) {
                    if (!empty($scopeData[$key])) {
                        continue 2;
                    }
                }

                // Skip the create route when creation is disabled for the entity.
                if ($entry['class'] === CreateHandler::class
                    && ($this->metadata->get("scopes.$entityName.createDisabled") || $this->metadata->get("clientDefs.$entityName.createDisabled"))
                ) {
                    continue;
                }

                // Skip the update route when editing is disabled for the entity.
                if ($entry['class'] === UpdateHandler::class
                    && $this->metadata->get("scopes.$entityName.editDisabled")
                ) {
                    continue;
                }

                // Skip the delete route when deleting is disabled for the entity.
                if ($entry['class'] === DeleteHandler::class
                    && $this->metadata->get("scopes.$entityName.deleteDisabled")
                ) {
                    continue;
                }

                // Only register the kanban list route for entities that have kanban enabled.
                if ($entry['class'] === ListKanbanHandler::class
                    && !$this->metadata->get("clientDefs.$entityName.kanbanViewMode")
                ) {
                    continue;
                }

                /** @var Route $routeAttr */
                $routeAttr = $entry['route'];

                $routes[] = [
                    'path'           => '/api' . str_replace('{entityName}', $entityName, $routeAttr->path),
                    'methods'        => array_map('strtoupper', (array) $routeAttr->methods),
                    'handlerClass'   => $entry['class'],
                    'auth'           => $routeAttr->auth,
                    'openapi'        => !empty($scopeData['openApiHidden']) ? [] : $this->buildOpenApiEntry($routeAttr, $entityName),
                    'schemaEntities' => [],
                    'entityName'     => $entityName,
                ];
            }
        }

        return $routes;
    }

    private function compileDirectHandlerRoutes(): array
    {
        $routes = [];

        foreach ($this->handlerRegistry->getHandlerClasses() as $className) {
            if (!class_exists($className)) {
                continue;
            }

            $ref        = new \ReflectionClass($className);
            $routeAttrs = $ref->getAttributes(Route::class);

            foreach ($routeAttrs as $attrObj) {
                $routeAttr = $attrObj->newInstance();

                if (empty($routeAttr->responses) || $routeAttr->operationId === '') {
                    continue;
                }

                $routes[] = [
                    'path'               => '/api' . $routeAttr->path,
                    'methods'            => array_map('strtoupper', (array) $routeAttr->methods),
                    'handlerClass'       => $className,
                    'auth'               => $routeAttr->auth,
                    'openapi'            => $routeAttr->hidden ? [] : $this->buildOpenApiEntry($routeAttr),
                    'schemaEntities'     => $routeAttr->entities,
                    'skipActionHistory'  => $routeAttr->skipActionHistory,
                    'rateLimit'          => $routeAttr->rateLimit,
                ];
            }
        }

        return $routes;
    }

    private function buildOpenApiEntry(Route $routeAttr, string $entityName = ''): array
    {
        $expanded = $entityName !== '';

        $tag = $expanded ? str_replace('{entityName}', $entityName, $routeAttr->tag) : $routeAttr->tag;

        $responses = [];
        foreach ($routeAttr->responses as $code => $response) {
            $responses[(string) $code] = $expanded
                ? $this->substituteEntitySchemaRef($response, $entityName)
                : $response;
        }

        $entry = [
            'tags'        => [$tag],
            'summary'     => $expanded
                ? str_replace('{entityName}', $entityName, $routeAttr->summary)
                : $routeAttr->summary,
            'description' => $expanded
                ? str_replace('{entityName}', $entityName, $routeAttr->description)
                : $routeAttr->description,
            'operationId' => $routeAttr->getOperationId($entityName),
            'responses'   => $responses,
            'security'    => $routeAttr->auth
                ? OpenApiGenerator::AUTH_SECURITY
                : [],
        ];

        if ($routeAttr->deprecated) {
            $entry['deprecated'] = true;
        }

        if (!empty($routeAttr->parameters)) {
            $parameters = [];
            foreach ($routeAttr->parameters as $parameter) {
                // Strip the {entityName} path parameter — it is baked into the concrete path
                if ($expanded && ($parameter['name'] ?? '') === 'entityName') {
                    continue;
                }

                // A parameter may be taken only by the entities having the scope keys it requires
                if ($expanded && !$this->hasScopeKeys($entityName, $parameter['x-requires'] ?? [])) {
                    continue;
                }
                unset($parameter['x-requires']);

                $parameters[] = $parameter;
            }

            if (!empty($parameters)) {
                $entry['parameters'] = $parameters;
            }
        }

        if (!empty($routeAttr->requestBody)) {
            $entry['requestBody'] = $expanded
                ? $this->substituteEntitySchemaRef($routeAttr->requestBody, $entityName)
                : $routeAttr->requestBody;
        }

        return $entry;
    }

    /**
     * @param string[] $keys
     */
    private function hasScopeKeys(string $entityName, array $keys): bool
    {
        foreach ($keys as $key) {
            if (empty($this->metadata->get(['scopes', $entityName, $key]))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Recursively substitutes entity schema sentinels with concrete `$ref` values:
     * - `['x-entity-read' => true]`  → `$ref: #/components/schemas/{entityName}`
     * - `['x-entity-post' => true]`  → `$ref: #/components/schemas/{entityName}Post`
     * - `['x-entity-patch' => true]` → `$ref: #/components/schemas/{entityName}Patch`
     */
    private function substituteEntitySchemaRef(array $data, string $entityName): array
    {
        // Handle case where the entire array IS the sentinel (e.g. used inside `items`)
        if ($data === ['x-entity-read' => true]) {
            return ['$ref' => "#/components/schemas/$entityName"];
        }
        if ($data === ['x-entity-post' => true]) {
            return ['$ref' => "#/components/schemas/{$entityName}Post"];
        }
        if ($data === ['x-entity-patch' => true]) {
            return ['$ref' => "#/components/schemas/{$entityName}Patch"];
        }

        if (isset($data['schema'])) {
            if ($data['schema'] === ['x-entity-read' => true]) {
                $data['schema'] = ['$ref' => "#/components/schemas/$entityName"];
                return $data;
            }
            if ($data['schema'] === ['x-entity-post' => true]) {
                $data['schema'] = ['$ref' => "#/components/schemas/{$entityName}Post"];
                return $data;
            }
            if ($data['schema'] === ['x-entity-patch' => true]) {
                $data['schema'] = ['$ref' => "#/components/schemas/{$entityName}Patch"];
                return $data;
            }
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->substituteEntitySchemaRef($value, $entityName);
            }
        }

        return $data;
    }

    /**
     * @return array<array{class:string,route:Route,types:string[],excludeEntities:string[],requires:string[],requiresAbsent:string[]}>
     */
    private function collectEntityTypeHandlerEntries(): array
    {
        $entries = [];
        $dir     = CORE_PATH . '/Atro/Core/EntityTypeHandlers/';

        if (!is_dir($dir)) {
            return $entries;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative  = substr($file->getPathname(), strlen(CORE_PATH) + 1, -4);
            $className = str_replace('/', '\\', $relative);

            if (!class_exists($className)) {
                continue;
            }

            $ref             = new \ReflectionClass($className);
            $entityTypeAttrs = $ref->getAttributes(EntityType::class);
            $routeAttrs      = $ref->getAttributes(Route::class);

            if (empty($entityTypeAttrs) || empty($routeAttrs)) {
                continue;
            }

            $entityTypeAttr = $entityTypeAttrs[0]->newInstance();

            foreach ($routeAttrs as $routeAttrObj) {
                $routeAttr = $routeAttrObj->newInstance();

                if (empty($routeAttr->responses) || $routeAttr->operationId === '') {
                    continue;
                }

                $entries[] = [
                    'class'           => $className,
                    'route'           => $routeAttr,
                    'types'           => $entityTypeAttr->types,
                    'excludeEntities' => $entityTypeAttr->excludeEntities,
                    'requires'        => $entityTypeAttr->requires,
                    'requiresAbsent'  => $entityTypeAttr->requiresAbsent,
                ];
            }
        }

        return $entries;
    }

    /**
     * Collects entity exclusions declared by all modules via getEntityTypeHandlerExcludes().
     * Returns a merged map of handler FQCN → entity names to exclude.
     *
     * @return array<class-string, string[]>
     */
    private function collectModuleEntityTypeExcludes(): array
    {
        $result = [];

        foreach ($this->moduleManager->getModules() as $module) {
            foreach ($module->getEntityTypeHandlerExcludes() as $handlerClass => $entities) {
                foreach ($entities as $entity) {
                    $result[$handlerClass][] = $entity;
                }
            }
        }

        return $result;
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
}
