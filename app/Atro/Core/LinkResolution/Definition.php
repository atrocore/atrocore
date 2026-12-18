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

namespace Atro\Core\LinkResolution;

use Atro\Core\LinkResolution\Exceptions\InvalidDefinition;

class Definition
{
    public static function build(array $row, array $scopes, array $entityDefs): array
    {
        $contributor  = (string)($row['contributorEntityId'] ?? '');
        $original     = (string)($row['originalLinkEntityId'] ?? '');
        $sourceLink   = !empty($row['sourceLinkField']) ? (string)$row['sourceLinkField'] : null;
        $resolvedLink = (string)($row['resolvedLinkField'] ?? '');

        $contributorScope = $scopes[$contributor] ?? [];
        if (empty($contributorScope['primaryEntityId']) || ($contributorScope['role'] ?? null) !== 'contributor') {
            throw new InvalidDefinition('contributorEntityInvalid', [$contributor]);
        }

        $resolvedLinkDefs  = $entityDefs[$contributor]['links'][$resolvedLink] ?? [];
        $resolvedFieldDefs = $entityDefs[$contributor]['fields'][$resolvedLink] ?? [];
        $masterEntity      = $resolvedLinkDefs['entity'] ?? null;

        if (empty($masterEntity)
            || ($resolvedLinkDefs['type'] ?? null) !== 'belongsTo'
            || $resolvedLink === 'masterRecord'
            || !empty($resolvedFieldDefs['readOnly'])) {
            throw new InvalidDefinition('resolvedLinkFieldInvalid', [$resolvedLink]);
        }

        $graph = new PipelineGraph($scopes);

        $linkedContributor = $graph->getContributorEntity($masterEntity);
        if (empty($linkedContributor)) {
            throw new InvalidDefinition('resolvedLinkFieldInvalid', [$resolvedLink]);
        }

        $backPaths = $graph->findPaths($original, $contributor);
        if (count($backPaths) === 0) {
            throw new InvalidDefinition('originalLinkEntityHasNoPipeline', [$original, $contributor]);
        }
        if (count($backPaths) > 1) {
            throw new InvalidDefinition('originalLinkEntityHasSeveralPipelines', [$original, $contributor]);
        }

        $start = $original;
        if ($sourceLink !== null) {
            $sourceLinkDefs  = $entityDefs[$original]['links'][$sourceLink] ?? [];
            $sourceFieldDefs = $entityDefs[$original]['fields'][$sourceLink] ?? [];
            $start           = $sourceLinkDefs['entity'] ?? null;

            if (empty($start)
                || ($sourceLinkDefs['type'] ?? null) !== 'belongsTo'
                || !empty($sourceFieldDefs['readOnly'])
                || !in_array($scopes[$start]['type'] ?? null, ['Base', 'Hierarchy'], true)) {
                throw new InvalidDefinition('sourceLinkFieldInvalid', [$sourceLink]);
            }
        }

        $forwardPaths = $graph->findPaths($start, $linkedContributor);
        if (count($forwardPaths) === 0) {
            throw new InvalidDefinition('linkedEntityHasNoPipeline', [$start, $linkedContributor]);
        }
        if (count($forwardPaths) > 1) {
            throw new InvalidDefinition('linkedEntityHasSeveralPipelines', [$start, $linkedContributor]);
        }

        return [
            'contributorEntity'        => $contributor,
            'originalLinkEntity'       => $original,
            'sourceLinkField'          => $sourceLink,
            'resolvedLinkField'        => $resolvedLink,
            'originalLinkField'        => 'original' . ucfirst($resolvedLink),
            'originalLinkTargetEntity' => $sourceLink !== null ? $start : $linkedContributor,
            'linkedContributorEntity'  => $linkedContributor,
            'masterEntity'             => $masterEntity,
            'backPath'                 => $backPaths[0],
            'forwardPath'              => $forwardPaths[0],
        ];
    }
}
