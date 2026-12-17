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

namespace Atro\Handlers\ActionTypeResolveLink;

use Atro\Handlers\Action\AbstractActionTypeAsyncHandler;
use Atro\Core\Routing\Route;

#[Route(
    path: '/ActionTypeResolveLink/{id}/resolveLinkAsync',
    methods: [
        'POST',
    ],
    summary: 'Execute Resolve Link action asynchronously',
    description: 'Schedules the specified Resolve Link action as a background job and returns immediately with the job ID.',
    tag: 'ActionTypeResolveLink',
    operationId: 'executeResolveLinkActionAsync',
    parameters: [
        [
            'name'        => 'id',
            'in'          => 'path',
            'required'    => true,
            'description' => 'Action record ID.',
            'schema'      => [
                'type' => 'string',
            ],
        ],
    ],
    requestBody: [
        'required' => false,
        'content'  => [
            'application/json' => [
                'schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'entityId' => [
                            'type'        => 'string',
                            'description' => 'ID of the entity record that provides context for condition evaluation and template rendering. Its fields are accessible as `{{ entity.* }}` in Twig expressions. Does not select which records the action operates on — use `where` for that.',
                        ],
                        'where'    => [
                            'type'        => 'array',
                            'description' => 'Standard AtroCore filter conditions that select the records the action operates on. The action runs once for every matching record.',
                            'items'       => ['type' => 'object'],
                        ],
                    ],
                ],
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'The action has been scheduled as a background job.',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'jobId' => [
                                'type'        => 'string',
                                'description' => 'ID of the created background job.',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
)]
class ResolveLinkAsyncHandler extends AbstractActionTypeAsyncHandler
{
}
