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

namespace Atro\Core\EntityTypeHandlers;

use Atro\Core\Exceptions\Error;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Atro\Core\Routing\EntityType;
use Atro\Handlers\AbstractHandler;

#[Route(
    path: '/{entityName}',
    methods: [
        'POST',
    ],
    summary: 'Creates a record',
    description: 'Creates a new record for the specified entity.',
    tag: '{entityName}',
    operationId: 'create{entityName}',
    parameters: [
        [
            'name'     => 'entityName',
            'in'       => 'path',
            'required' => true,
            'schema'   => [
                'type' => 'string',
            ],
        ],
        [
            'name'        => 'withRelationships',
            'in'          => 'query',
            'required'    => false,
            'description' => 'Comma-separated list of linkMultiple field names to include in the response',
            'schema'      => [
                'type' => 'string',
            ],
        ],
    ],
    requestBody: [
        'required' => true,
        'content'  => [
            'application/json' => [
                'schema' => [
                    'x-entity-post' => true,
                ],
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'Entity record',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'x-entity-read' => true,
                    ],
                ],
            ],
        ],
    ],
)]
#[EntityType(types: ['Base', 'Hierarchy', 'Relation', 'ReferenceData', 'Subtype'], excludeEntities: ['UserProfile', 'MatchedRecord', 'Store', 'ActionExecution', 'Job', 'Bookmark', 'File', 'SoftwarePackage'], requiresAbsent: ['hasSubtypes'])]
class CreateHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $entityName = $this->getEntityName($request);

        if (!$this->getAcl()->check($entityName, 'create')) {
            throw new Forbidden();
        }

        $data              = $this->getRequestBody($request);
        $withRelationships = $request->getQueryParams()['withRelationships'] ?? null;
        $service           = $this->getRecordService($entityName);

        $context = $this->startActionExecution('createRecord', $entityName);
        try {
            $id = $service->createEntity($data);
        } catch (\Throwable $e) {
            $context->fail($e);
            throw $e;
        } finally {
            $context->finish();
        }

        $entity = $service->prepareEntityById($id, withRelationships: $withRelationships);
        if (empty($entity)) {
            throw new Error();
        }

        return new JsonResponse((array) $entity->getValueMap());
    }
}