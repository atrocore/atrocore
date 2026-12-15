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
    path: '/LinkResolution/suggestValues',
    methods: [
        'POST',
    ],
    summary: 'Suggest values for a link resolution that is entered in a form',
    description: 'Calculates the original link entity, the resolved link and the source link of a link resolution from the contributor entity and the data pipelines. A value is only suggested when it follows unambiguously from the pipelines; a value that is already valid is kept. The response has the format of a suggested value, so that the form can apply it.',
    tag: 'LinkResolution',
    operationId: 'suggestLinkResolutionValues',
    requestBody: [
        'required' => false,
        'content'  => [
            'application/json' => [
                'schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'uiRecord' => [
                            'type'        => 'object',
                            'description' => 'The current, unsaved values of the form, keyed by field name.',
                            'properties'  => [
                                'contributorEntityId'  => [
                                    'type'        => 'string',
                                    'nullable'    => true,
                                    'description' => 'Name of the contributor entity (e.g. "MaschineContributor"). Nothing is suggested while it is empty.',
                                ],
                                'originalLinkEntityId' => [
                                    'type'        => 'string',
                                    'nullable'    => true,
                                    'description' => 'Name of the original link entity (e.g. "MaschineSource"), when the form holds it.',
                                ],
                                'resolvedLinkField'    => [
                                    'type'        => 'string',
                                    'nullable'    => true,
                                    'description' => 'Name of the resolved link of the contributor entity, when the form holds it.',
                                ],
                                'sourceLinkField'      => [
                                    'type'        => 'string',
                                    'nullable'    => true,
                                    'description' => 'Name of the link of the original link entity to the linked record, when the form holds it.',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'The values to set on the form.',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'toUpdate' => [
                                'type'        => 'boolean',
                                'description' => '`true` when the values are to be set on the form.',
                            ],
                            'data'     => [
                                'type'        => 'object',
                                'description' => 'The suggested values, keyed by field name. Only the values that differ from the form are present; a value that cannot be determined is `null`.',
                                'properties'  => [
                                    'originalLinkEntityId'   => [
                                        'type'        => 'string',
                                        'nullable'    => true,
                                        'description' => 'Name of the entity at the start of the data pipelines of the contributor entity, when there is exactly one.',
                                    ],
                                    'originalLinkEntityName' => [
                                        'type'        => 'string',
                                        'nullable'    => true,
                                        'description' => 'Label of the original link entity.',
                                    ],
                                    'resolvedLinkField'      => [
                                        'type'        => 'string',
                                        'nullable'    => true,
                                        'description' => 'Name of the resolved link, when the contributor entity has exactly one link that can be resolved.',
                                    ],
                                    'sourceLinkField'        => [
                                        'type'        => 'string',
                                        'nullable'    => true,
                                        'description' => 'Name of the link of the original link entity to the linked record, when exactly one link leads to the linked contributor entity. It is empty when the original link entity itself has a data pipeline to it.',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        403 => [
            'description' => 'Current user may neither read nor create link resolutions.',
        ],
    ],
)]
class SuggestValuesHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $data = $this->getRequestBody($request);

        return new JsonResponse([
            'toUpdate' => true,
            'data'     => $this->getRecordService('LinkResolution')->suggestValues($data->uiRecord ?? new \stdClass()),
        ]);
    }
}
