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

namespace Atro\Handlers\LinkResolution;

use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/LinkResolution/resolvedLinkFields',
    methods: [
        'GET',
    ],
    summary: 'List the link fields usable as the resolved link',
    description: 'Returns the links of the given contributor entity to master entities that have a contributor entity. The resolved link is filled with the master record of the linked record.',
    tag: 'LinkResolution',
    operationId: 'getLinkResolutionResolvedLinkFields',
    parameters: [
        [
            'name'        => 'entityName',
            'in'          => 'query',
            'required'    => false,
            'description' => 'Name of the contributor entity (e.g. "MaschineContributor"). When it is empty, an empty list is returned.',
            'schema'      => [
                'type' => 'string',
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'The link fields that can be selected, sorted by name',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'  => 'array',
                        'items' => [
                            'type'       => 'object',
                            'properties' => [
                                'id'   => [
                                    'type'        => 'string',
                                    'description' => 'Name of the link field',
                                ],
                                'name' => [
                                    'type'        => 'string',
                                    'description' => 'Translated label of the link field',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        403 => [
            'description' => 'Current user does not have read access to link resolutions.',
        ],
        404 => [
            'description' => 'The entity does not exist.',
        ],
    ],
)]
class ResolvedLinkFieldsHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $entityName = $request->getQueryParams()['entityName'] ?? '';

        return new JsonResponse($this->getRecordService('LinkResolution')->getResolvedLinkFields($entityName));
    }
}
