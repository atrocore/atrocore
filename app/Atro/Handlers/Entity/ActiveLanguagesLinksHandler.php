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

namespace Atro\Handlers\Entity;

use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/Entity/activeLanguagesLinks',
    methods: [
        'GET',
    ],
    summary: 'Get the links that can define the active languages of an entity',
    description: 'Returns the link paths that can be used as the Active Languages Link of an entity: the links of the entity to Languages and the links to Languages of the related entities, e.g. `channels.languages`. Accessible by administrators only.',
    tag: 'Entity',
    operationId: 'getEntityActiveLanguagesLinks',
    parameters: [
        [
            'name'        => 'entityName',
            'in'          => 'query',
            'required'    => false,
            'description' => 'Code of the entity. An empty list is returned when it is omitted.',
            'schema'      => [
                'type'    => 'string',
                'example' => 'Product',
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'Link paths sorted by label',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'  => 'array',
                        'items' => [
                            'type'       => 'object',
                            'properties' => [
                                'id'   => [
                                    'type'        => 'string',
                                    'description' => 'Link path stored in the Active Languages Link option',
                                    'example'     => 'channels.languages',
                                ],
                                'name' => [
                                    'type'        => 'string',
                                    'description' => 'Translated label of the link path',
                                    'example'     => 'Channels.Languages',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        403 => [
            'description' => 'Forbidden — only administrators can read the links',
        ],
        404 => [
            'description' => 'Not found — no entity with the given code exists',
        ],
    ],
)]
class ActiveLanguagesLinksHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $entityName = $request->getQueryParams()['entityName'] ?? '';

        return new JsonResponse($this->getRecordService('Entity')->getActiveLanguagesLinks($entityName));
    }
}
