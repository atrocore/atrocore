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

namespace Atro\Handlers\Consolidation;

use Atro\Core\Exceptions\NotFound;
use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/Consolidation/{id}/consolidateByKey',
    methods: [
        'POST',
    ],
    summary: 'Consolidate all contributor records by key',
    description: 'Creates a background job that groups all contributor records of the master entity by the links of the relation entity and creates or updates one master record per group. Available only for consolidations with the grouping "By Key".',
    tag: 'Consolidation',
    operationId: 'consolidateByKey',
    parameters: [
        [
            'name'        => 'id',
            'in'          => 'path',
            'required'    => true,
            'description' => 'ID of the consolidation',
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
        400 => [
            'description' => 'The grouping of the consolidation is not "By Key".',
        ],
        403 => [
            'description' => 'Current user does not have edit access to consolidations.',
        ],
        404 => [
            'description' => 'The consolidation does not exist.',
        ],
    ],
)]
class ConsolidateByKeyHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $consolidation = $this->getEntityManager()->getEntity('Consolidation', $request->getAttribute('id'));
        if (empty($consolidation)) {
            throw new NotFound();
        }

        return new JsonResponse(['jobId' => $this->getRecordService('Consolidation')->consolidateByKeyViaJob($consolidation)]);
    }
}
