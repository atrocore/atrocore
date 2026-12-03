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
        'GET',
    ],
    summary: 'Returns a collection of records',
    description: 'Returns a collection of records for the specified entity.',
    tag: '{entityName}',
    operationId: 'list{entityNamePlural}',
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
            'name'        => 'select',
            'in'          => 'query',
            'required'    => false,
            'description' => 'Comma-separated fields',
            'schema'      => [
                'type'    => 'string',
                'example' => 'id,name,createdAt',
            ],
        ],
        [
            'name'        => 'subtypeFields',
            'in'          => 'query',
            'required'    => false,
            'description' => 'Comma-separated fields of the subtypes, each named "<Subtype>_<field>". They are returned in "_meta.subtypeFields" of the records of these subtypes. The same names are taken by "where" and "sortBy". A name without the subtype, e.g. "conditionalDisableOptions", stands for the field in every subtype that defines it, and is returned under its own name. Entities of type ReferenceData take only such names.',
            'x-requires'  => [
                'hasSubtypeFields',
            ],
            'schema'      => [
                'type'    => 'string',
                'example' => 'ConnectionTypeSmtp_smtpServer,ConnectionTypeFtp_host',
            ],
        ],
        [
            'name'     => 'where',
            'in'       => 'query',
            'required' => false,
            'schema'   => [
                'anyOf' => [
                    [
                        'type' => 'array',
                    ],
                    [
                        'type' => 'object',
                    ],
                    [
                        'type' => 'string',
                    ],
                ],
            ],
        ],
        [
            'name'     => 'offset',
            'in'       => 'query',
            'required' => false,
            'schema'   => [
                'type'    => 'integer',
                'example' => 0,
            ],
        ],
        [
            'name'     => 'maxSize',
            'in'       => 'query',
            'required' => false,
            'schema'   => [
                'type'    => 'integer',
                'example' => 50,
            ],
        ],
        [
            'name'     => 'sortBy',
            'in'       => 'query',
            'required' => false,
            'schema'   => [
                'type'    => 'string',
                'example' => 'name',
            ],
        ],
        [
            'name'     => 'asc',
            'in'       => 'query',
            'required' => false,
            'schema'   => [
                'anyOf'   => [
                    [
                        'type' => 'boolean',
                    ],
                    [
                        'type' => 'string',
                    ],
                ],
                'example' => true,
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'Collection of records',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'total' => [
                                'type' => 'integer',
                            ],
                            'list'  => [
                                'type'  => 'array',
                                'items' => [
                                    'x-entity-read' => true,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
)]
#[EntityType(types: ['Base', 'Hierarchy', 'Archive', 'Relation', 'ReferenceData', 'Subtype'], excludeEntities: ['UserProfile', 'MatchedRecord', 'Notification', 'Bookmark'])]
class ListHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $entityName = $this->getEntityName($request);

        if (!$this->getAcl()->check($entityName, 'read')) {
            throw new Forbidden();
        }

        $params = $this->buildListParams($request);
        $result = $this->getRecordService($entityName)->findEntities($params);

        return new JsonResponse($this->buildListResult($result, $params));
    }
}