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

use Atro\Core\Exceptions\NotFound;
use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/LinkResolution/{id}/resolve',
    methods: [
        'POST',
    ],
    summary: 'Resolve the links of all contributor records',
    description: 'Creates a background job that resolves the links of all records of the contributor entity of the link resolution.',
    tag: 'LinkResolution',
    operationId: 'resolveLinkResolutionLinks',
    parameters: [
        [
            'name'        => 'id',
            'in'          => 'path',
            'required'    => true,
            'description' => 'ID of the link resolution',
            'schema'      => [
                'type' => 'string',
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'Reference to the created background job',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'jobId' => [
                                'type'        => 'string',
                                'description' => 'ID of the created background job',
                            ],
                        ],
                    ],
                ],
            ],
        ],
        403 => [
            'description' => 'Current user does not have edit access to link resolutions.',
        ],
        404 => [
            'description' => 'The link resolution does not exist.',
        ],
    ],
)]
class ResolveHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $linkResolution = $this->getEntityManager()->getEntity('LinkResolution', $request->getAttribute('id'));
        if (empty($linkResolution)) {
            throw new NotFound();
        }

        return new JsonResponse(['jobId' => $this->getRecordService('LinkResolution')->resolveViaJob($linkResolution)]);
    }
}
