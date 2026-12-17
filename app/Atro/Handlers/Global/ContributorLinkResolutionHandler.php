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

use Atro\Core\Http\Response\BoolResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/contributorLinkResolution',
    methods: [
        'POST',
    ],
    summary: 'Resolve the links of a contributor record',
    description: 'Resolves all links of the specified contributor record to master records, for every link resolution of its entity. The links are resolved immediately.',
    tag: 'Global',
    operationId: 'resolveContributorRecordLinks',
    requestBody: [
        'required' => true,
        'content'  => [
            'application/json' => [
                'schema' => [
                    'type'       => 'object',
                    'required'   => [
                        'entityName',
                        'id',
                    ],
                    'properties' => [
                        'entityName' => [
                            'type'        => 'string',
                            'description' => 'Name of an entity that is the contributor of a link resolution.',
                            'example'     => 'Product',
                        ],
                        'id'         => [
                            'type'        => 'string',
                            'description' => 'ID of the contributor record whose links will be resolved.',
                            'example'     => 'some-id',
                        ],
                    ],
                ],
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'Whether the links of the record were resolved',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type' => 'boolean',
                    ],
                ],
            ],
        ],
        400 => [
            'description' => 'Bad request — the entity is not a contributor of a link resolution',
        ],
        403 => [
            'description' => 'Forbidden — the current user does not have edit access to the record',
        ],
        404 => [
            'description' => 'Not found — no record with the given ID exists',
        ],
    ],
)]
class ContributorLinkResolutionHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $data = $this->getRequestBody($request);

        $this->getServiceFactory()->create('LinkResolution')->resolveRecordLinksById($data->entityName, $data->id);

        return new BoolResponse(true);
    }
}
