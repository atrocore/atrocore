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

namespace Atro\Handlers\ActionTypeUpdateCurrencyExchangeViaEcb;

use Atro\Handlers\Action\AbstractActionTypeSyncHandler;
use Atro\Core\Routing\Route;

#[Route(
    path: '/ActionTypeUpdateCurrencyExchangeViaEcb/{id}/updateCurrencyExchangeViaEcb',
    methods: [
        'POST',
    ],
    summary: 'Start Update Currency Exchange via ECB action',
    description: 'Starts the specified Update Currency Exchange via ECB action: the work is done by a background job, the response is returned immediately. Updates the currency exchange rates with the rates of the European Central Bank.',
    tag: 'ActionTypeUpdateCurrencyExchangeViaEcb',
    operationId: 'executeUpdateCurrencyExchangeViaEcbAction',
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
class UpdateCurrencyExchangeViaEcbHandler extends AbstractActionTypeSyncHandler
{
}
