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

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Http\Response\BoolResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Atro\Core\Services\AbstractRecordService;
use Atro\Core\Services\Interfaces\SortableInterface;

#[Route(
    path: '/entityRelationSortOrder',
    methods: [
        'PATCH',
    ],
    summary: 'Sort linked records',
    description: 'Puts the records linked to the specified entity record via the given relation in the given order.

**How to use:**
- `entityName` — the entity name (e.g. `Category`).
- `id` — the ID of the record.
- `link` — the relation name as defined in `entityDefs.{entityName}.links` (e.g. `products`). The relation has to define the `sortField` parameter.
- `ids` — the IDs of the linked records in the new order.
- `offset` — the position of the first record of `ids` among all linked records, `0` by default. The other linked records keep their order around the sorted ones.
- `relationWhere` — the values of the fields of the relation entity that limit the sorted records, e.g. `{"associationId": "..."}` to sort the associated records of one association. Only for the many-to-many relations.',
    tag: 'Global',
    operationId: 'sortRelatedRecords',
    requestBody: [
        'required' => true,
        'content'  => [
            'application/json' => [
                'schema' => [
                    'type'       => 'object',
                    'required'   => [
                        'entityName',
                        'id',
                        'link',
                        'ids',
                    ],
                    'properties' => [
                        'entityName'    => [
                            'type'    => 'string',
                            'example' => 'Category',
                        ],
                        'id'            => [
                            'type' => 'string',
                        ],
                        'link'          => [
                            'type'    => 'string',
                            'example' => 'products',
                        ],
                        'ids'           => [
                            'type'  => 'array',
                            'items' => [
                                'type' => 'string',
                            ],
                        ],
                        'offset'        => [
                            'type'    => 'integer',
                            'minimum' => 0,
                            'default' => 0,
                        ],
                        'relationWhere' => [
                            'type'                 => 'object',
                            'additionalProperties' => [
                                'type' => 'string',
                            ],
                            'example'              => [
                                'associationId' => 'a01jz1n0t4sr8sx7msv5gf2ecmk',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'Success',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type' => 'boolean',
                    ],
                ],
            ],
        ],
    ],
)]
class EntityRelationSortOrderHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $data       = $this->getRequestBody($request);
        $entityName = (string)($data->entityName ?? '');
        $id         = (string)($data->id ?? '');
        $link       = (string)($data->link ?? '');

        if ($entityName === '' || $id === '' || $link === '' || !is_array($data->ids ?? null)) {
            throw new BadRequest();
        }

        if (isset($data->relationWhere) && !is_object($data->relationWhere)) {
            throw new BadRequest();
        }

        if (!$this->getAcl()->check($entityName, 'edit')) {
            throw new Forbidden();
        }

        /** @var AbstractRecordService $service */
        $service = $this->getRecordServiceWith($entityName, SortableInterface::class);

        return new BoolResponse(
            $service->updateRelationSortOrder($id, $link, $data->ids, (int)($data->offset ?? 0), (array)($data->relationWhere ?? []))
        );
    }
}
