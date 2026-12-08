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

namespace Atro\Handlers;

use Atro\Core\ActionExecutionContext;
use Atro\Core\EventManager\Event;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\Exceptions\UnsupportedMediaType;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\Language;
use Atro\Core\Utils\Metadata;
use Atro\Entities\User;
use Atro\Core\Services\AbstractService;
use Espo\Core\Acl;
use Atro\Core\ServiceFactory;
use Espo\ORM\EntityManager;
use Mezzio\Router\RouteResult;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;

abstract class AbstractHandler implements MiddlewareInterface
{
    public function __construct(protected readonly ContainerInterface $container)
    {
    }

    protected function getAcl(): Acl
    {
        return $this->container->get('acl');
    }

    protected function getUser(): User
    {
        return $this->container->get('user');
    }

    protected function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }

    protected function getConfig(): Config
    {
        return $this->container->get('config');
    }

    protected function getServiceFactory(): ServiceFactory
    {
        return $this->container->get('serviceFactory');
    }

    protected function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    protected function getLanguage(): Language
    {
        return $this->container->get('language');
    }

    /**
     * The changes made by the request are logged in the manual Action Execution, e.g. "Update Product". The handler
     * calls fail() of the context on an error and finish() at the end.
     */
    protected function startActionExecution(string $label, string $entityName): ActionExecutionContext
    {
        $name = sprintf(
            $this->getLanguage()->translate($label, 'labels', 'ActionExecution'),
            $this->getLanguage()->translate($entityName, 'scopeNames')
        );

        $context = $this->container->get(ActionExecutionContext::class);
        $context->start($name, $entityName);

        return $context;
    }

    protected function getEntityName(ServerRequestInterface $request): string
    {
        // For legacy variable routes, FastRoute sets entityName as a path parameter.
        $entityName = (string)$request->getAttribute('entityName', '');
        if ($entityName !== '') {
            return $entityName;
        }

        // For compiled static routes (EntityTypeHandler expanded paths), entityName
        // is stored in the route options instead of as a path parameter.
        $routeResult = $request->getAttribute(RouteResult::class);
        if ($routeResult instanceof RouteResult && !$routeResult->isFailure()) {
            $entityName = (string)($routeResult->getMatchedRoute()->getOptions()['entityName'] ?? '');
        }

        return $entityName;
    }

    protected function getRecordService(string $entityName): AbstractService
    {
        if (!$this->getServiceFactory()->checkExists($entityName)) {
            throw new NotFound("Entity '$entityName' not found.");
        }

        return $this->getServiceFactory()->create($entityName);
    }

    /**
     * The service of the entity, when the entity supports the operation: the service implements the interface of the
     * capability (Atro\Core\Services\Interfaces) or extends the template of the entity type.
     */
    protected function getRecordServiceWith(string $entityName, string $capability): AbstractService
    {
        $service = $this->getRecordService($entityName);
        if (!$service instanceof $capability) {
            throw new BadRequest("The operation is not available for the entity '$entityName'.");
        }

        return $service;
    }

    protected function getRequestBody(ServerRequestInterface $request): \stdClass
    {
        $body = (string)$request->getBody();

        if ($body !== '' && !str_starts_with(strtolower($request->getHeaderLine('Content-Type')), 'application/json')) {
            throw new UnsupportedMediaType('Content-Type must be application/json');
        }

        $decoded = $body !== '' ? json_decode($body) : null;

        if (is_array($decoded)) {
            return (object)$decoded;
        } else if ($decoded instanceof \stdClass) {
            return $decoded;
        } else {
            return new \stdClass();
        }
    }

    protected function prepareWhereQuery(mixed $where): mixed
    {
        if (is_string($where)) {
            $where = json_decode(
                str_replace(['"{', '}"', '\"', '\n', '\t'], ['{', '}', '"', '', ''], $where),
                true
            );
        }

        return $where;
    }

    protected function buildListParams(ServerRequestInterface $request, int $maxSizeLimit = 200): array
    {
        $qp = $request->getQueryParams();

        $params = [
            'where'          => $this->prepareWhereQuery($qp['where'] ?? null),
            'offset'         => isset($qp['offset']) ? (int)$qp['offset'] : null,
            'maxSize'        => !empty($qp['maxSize']) ? (int)$qp['maxSize'] : $maxSizeLimit,
            'asc'            => ($qp['asc'] ?? 'true') === 'true',
            'sortBy'         => $qp['sortBy'] ?? null,
            'q'              => $qp['q'] ?? null,
            'textFilter'     => $qp['textFilter'] ?? null,
            'totalOnly'      => ($qp['totalOnly'] ?? null) === 'true',
            'collectionOnly' => ($qp['collectionOnly'] ?? null) === 'true',
        ];

        if (!empty($qp['primaryFilter'])) {
            $params['primaryFilter'] = $qp['primaryFilter'];
        }
        if (!empty($qp['boolFilterList'])) {
            $params['boolFilterList'] = $qp['boolFilterList'];
        }
        if (!empty($qp['filterList'])) {
            $params['filterList'] = $qp['filterList'];
        }
        if (!empty($qp['select']) && is_string($qp['select'])) {
            $params['select'] = explode(',', $qp['select']);
        }
        if (!empty($qp['attributes'])) {
            $params['attributesIds'] = explode(',', $qp['attributes']);
        }
        if (($qp['allAttributes'] ?? null) === 'true' || ($qp['allAttributes'] ?? null) === '1') {
            $params['allAttributes'] = true;
        }
        if (!empty($qp['subtypeFields']) && is_string($qp['subtypeFields'])) {
            $params['subtypeFields'] = explode(',', $qp['subtypeFields']);
        }
        if (($qp['completeAttrDefs'] ?? null) === 'true' || ($qp['completeAttrDefs'] ?? null) === '1') {
            $params['completeAttrDefs'] = true;
        }

        // a module may turn its own query parameters into list params
        $event = new Event([
            'entityName'  => $this->getEntityName($request),
            'request'     => $request,
            'queryParams' => $qp,
            'params'      => $params
        ]);

        return $this->container->get('eventManager')->dispatch('Handler', 'afterBuildListParams', $event)->getArgument('params');
    }

    protected function buildListResult(array $result, array $params): array
    {
        if (!empty($params['totalOnly'])) {
            return ['total' => $result['total']];
        }

        if (isset($result['collection'])) {
            $list = $result['collection']->getValueMapList();
        } elseif (isset($result['list'])) {
            $list = $result['list'];
        } else {
            $list = [];
        }

        if (!empty($params['collectionOnly'])) {
            return ['list' => $list];
        }

        return [
            'total' => $result['total'] ?? null,
            'list'  => $list,
        ];
    }

    /**
     * A subtype record shares the stream of its supertype record, so following a subtype record means following the
     * supertype record, which has the same id. Returns the entity to work with.
     */
    protected function resolveSubtypeForStream(string $entityName): string
    {
        if (empty($this->getMetadata()->get(['scopes', $entityName, 'supertypeId']))) {
            return $entityName;
        }

        return $this->getMetadata()->get(['scopes', $entityName, 'supertypeId']);
    }

    protected function buildMassParams(\stdClass $data): array
    {
        $params = [];

        if (property_exists($data, 'where') && !empty($data->byWhere)) {
            $params['where'] = json_decode(json_encode($data->where), true);
            if (property_exists($data, 'selectData')) {
                $params['selectData'] = json_decode(json_encode($data->selectData), true);
            }
        } elseif (property_exists($data, 'ids')) {
            $params['ids'] = $data->ids;
        }

        return $params;
    }
}
