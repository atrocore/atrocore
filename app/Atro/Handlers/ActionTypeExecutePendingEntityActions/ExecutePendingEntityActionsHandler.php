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

namespace Atro\Handlers\ActionTypeExecutePendingEntityActions;

use Atro\Handlers\Action\AbstractActionTypeSyncHandler;
use Atro\Core\Routing\Route;

#[Route(
    path: '/ActionTypeExecutePendingEntityActions/{id}/executePendingEntityActions',
    methods: [
        'POST',
    ],
    summary: 'Start Execute Pending Entity Actions action',
    description: 'Starts the specified Execute Pending Entity Actions action: the work is done by a background job, the response is returned immediately. Gives the pending actions with the related records to the jobs executing them in parallel.',
    tag: 'ActionTypeExecutePendingEntityActions',
    operationId: 'executeExecutePendingEntityActionsAction',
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
                    'type' => 'object',
                ],
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'Execution result.',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'success' => [
                                'type' => 'boolean',
                            ],
                            'message' => [
                                'type'     => 'string',
                                'nullable' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ],
        404 => [
            'description' => 'Action record not found.',
        ],
    ],
)]
class ExecutePendingEntityActionsHandler extends AbstractActionTypeSyncHandler
{
}
