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

namespace Atro\Handlers\Global;

use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Core\Services\Interfaces\ComparableInterface;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/entityCompare',
    methods: [
        'POST',
    ],
    summary: 'Get the data to compare records',
    description: 'Returns the records to compare and, for each of them and each requested relation, the linked records and the records of the relation, so the comparison needs a single request.

**How to use:**
- `records` — the records to compare, each with its `entityName` and `id`, and a `versionId` to get the version of the record instead of its current state. The records must belong to the same entity: the records of an entity and the ones of its derivatives (change requests, contributors) can be compared with each other.
- `links` — the relations to load, as defined in `entityDefs.{entityName}.links`. Only many-to-many relations are returned, the others and the ones the user cannot read are left out. A relation is limited to 500 relation records for all the compared records together, a relation over the limit is returned as `tooMany` for all the records of the entity.

**Note:** The structure of the records depends on the entity type.',
    tag: 'Global',
    operationId: 'getEntityCompareData',
    requestBody: [
        'required' => true,
        'content'  => [
            'application/json' => [
                'schema' => [
                    'type'       => 'object',
                    'required'   => [
                        'records',
                    ],
                    'properties' => [
                        'records' => [
                            'type'        => 'array',
                            'description' => 'The records to compare.',
                            'items'       => [
                                'type'       => 'object',
                                'required'   => [
                                    'entityName',
                                    'id',
                                ],
                                'properties' => [
                                    'entityName' => [
                                        'type'        => 'string',
                                        'description' => 'Name of the entity of the record.',
                                        'example'     => 'Product',
                                    ],
                                    'id'         => [
                                        'type'        => 'string',
                                        'description' => 'ID of the record.',
                                        'example'     => 'some-id',
                                    ],
                                    'versionId'  => [
                                        'type'        => 'string',
                                        'description' => 'ID of a version of the record, to compare the version instead of the current state of the record.',
                                        'example'     => 'some-version-id',
                                    ],
                                ],
                            ],
                        ],
                        'links'   => [
                            'type'        => 'array',
                            'description' => 'Names of the relations to load.',
                            'items'       => [
                                'type'    => 'string',
                                'example' => 'channels',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'The records and the data of their relations.',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'list' => [
                                'type'        => 'array',
                                'description' => 'The compared records, in the order of the request.',
                                'items'       => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'entityName' => [
                                            'type'        => 'string',
                                            'description' => 'Name of the entity of the record.',
                                        ],
                                        'id'         => [
                                            'type'        => 'string',
                                            'description' => 'ID of the record.',
                                        ],
                                        'versionId'  => [
                                            'type'        => 'string',
                                            'description' => 'ID of the version of the record, if a version was requested.',
                                            'nullable'    => true,
                                        ],
                                        'record'     => [
                                            'type'        => 'object',
                                            'description' => 'The record, its structure depends on the entity type.',
                                        ],
                                        'meta'       => [
                                            'type'       => 'object',
                                            'properties' => [
                                                'relationships' => [
                                                    'type'                 => 'object',
                                                    'description'          => 'The data of the relations of the record by relation name.',
                                                    'additionalProperties' => [
                                                        'type'       => 'object',
                                                        'properties' => [
                                                            'total'          => [
                                                                'type'        => 'integer',
                                                                'description' => 'Number of the linked records, -1 when they are too many.',
                                                            ],
                                                            'tooMany'        => [
                                                                'type'        => 'boolean',
                                                                'description' => 'The relation of the compared records has too many records to be compared, the lists are empty.',
                                                            ],
                                                            'list'           => [
                                                                'type'        => 'array',
                                                                'description' => 'The records linked with the record, for a derivative related to derivatives the master records of the related derivatives.',
                                                                'items'       => [
                                                                    'type' => 'object',
                                                                ],
                                                            ],
                                                            'relationList'   => [
                                                                'type'        => 'array',
                                                                'description' => 'The records of the relation between the record and the linked records.',
                                                                'items'       => [
                                                                    'type' => 'object',
                                                                ],
                                                            ],
                                                            'relatedRecords' => [
                                                                'type'        => 'array',
                                                                'description' => 'The derivatives (change requests, contributors) related to a derivative, only for a derivative related to derivatives.',
                                                                'items'       => [
                                                                    'type'       => 'object',
                                                                    'properties' => [
                                                                        'id'             => [
                                                                            'type'        => 'string',
                                                                            'description' => 'ID of the related derivative.',
                                                                        ],
                                                                        'masterRecordId' => [
                                                                            'type'        => 'string',
                                                                            'description' => 'ID of the master record of the related derivative.',
                                                                            'nullable'    => true,
                                                                        ],
                                                                    ],
                                                                ],
                                                            ],
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        400 => [
            'description' => 'The records are missing, there are too many of them, they do not belong to the same entity or they cannot be compared',
        ],
        403 => [
            'description' => 'Access denied',
        ],
        404 => [
            'description' => 'A record or the entity was not found',
        ],
    ],
)]
class EntityCompareHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $data = $this->getRequestBody($request);

        $records = json_decode(json_encode($data->records), true);

        $service = $this->getRecordServiceWith($records[0]['entityName'] ?? '', ComparableInterface::class);

        return new JsonResponse($service->getCompareData($records, $data->links ?? []));
    }
}
