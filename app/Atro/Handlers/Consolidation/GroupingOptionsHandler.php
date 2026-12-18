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

use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/Consolidation/groupingOptions',
    methods: [
        'GET',
    ],
    summary: 'List the groupings available for a master entity',
    description: 'Returns the groupings that can be selected for the consolidation of the given master entity. Grouping by key is available for relation entities only.',
    tag: 'Consolidation',
    operationId: 'getConsolidationGroupingOptions',
    parameters: [
        [
            'name'        => 'entityName',
            'in'          => 'query',
            'required'    => false,
            'description' => 'Name of the master entity (e.g. "ProductCategory"). When it is empty, only grouping by matching is returned.',
            'schema'      => [
                'type' => 'string',
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'The groupings that can be selected',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'  => 'array',
                        'items' => [
                            'type'       => 'object',
                            'properties' => [
                                'id'   => [
                                    'type'        => 'string',
                                    'description' => 'Code of the grouping',
                                ],
                                'name' => [
                                    'type'        => 'string',
                                    'description' => 'Translated label of the grouping',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
)]
class GroupingOptionsHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $entityName = $request->getQueryParams()['entityName'] ?? '';

        return new JsonResponse($this->getRecordService('Consolidation')->getGroupingOptions($entityName));
    }
}
