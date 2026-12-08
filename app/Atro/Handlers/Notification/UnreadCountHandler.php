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

namespace Atro\Handlers\Notification;

use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/Notification/unreadCount',
    methods: [
        'GET',
    ],
    summary: 'Returns the number of unread notifications',
    description: 'Returns the number of unread notifications of the currently authenticated user. The number is also stored in the public data, where the clients read it from.',
    tag: 'Notification',
    operationId: 'getUnreadNotificationsCount',
    responses: [
        200 => [
            'description' => 'Number of unread notifications',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'count' => [
                                'type'        => 'integer',
                                'description' => 'Number of unread notifications of the current user',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
)]
class UnreadCountHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return new JsonResponse([
            'count' => $this->getServiceFactory()->create('Notification')->getNotReadCount($this->getUser()->id),
        ]);
    }
}
