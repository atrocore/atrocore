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

namespace Atro\Services;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\LinkResolution\PipelineGraph;
use Atro\Core\Templates\Services\Base;
use Espo\ORM\Entity;

class LinkResolution extends Base
{
    public function putAclMeta(Entity $entity): void
    {
        parent::putAclMeta($entity);

        $entity->setAvailableAction('resolveLinks', $this->getAcl()->check($entity, 'edit'));
    }

    public function getSourceLinkFields(string $entityName): array
    {
        $this->checkReadAccess();

        return $this->getLinkFieldOptions($entityName, fn(string $target) => in_array($this->getMetadata()->get(['scopes', $target, 'type']), ['Base', 'Hierarchy'], true));
    }

    public function getResolvedLinkFields(string $entityName): array
    {
        $this->checkReadAccess();

        $graph  = new PipelineGraph($this->getMetadata()->get('scopes', []));
        $result = $this->getLinkFieldOptions($entityName, fn(string $target) => !empty($graph->getContributorEntity($target)));

        return array_values(array_filter($result, fn(array $item) => $item['id'] !== 'masterRecord'));
    }

    public function suggestValues(\stdClass $uiRecord): array
    {
        if (!$this->getAcl()->check('LinkResolution', 'read') && !$this->getAcl()->check('LinkResolution', 'create')) {
            throw new Forbidden();
        }

        $contributor = (string)($uiRecord->contributorEntityId ?? '');
        if ($contributor === '' || empty($this->getMetadata()->get(['scopes', $contributor]))) {
            return [];
        }

        $scopes = $this->getMetadata()->get('scopes', []);
        $graph  = new PipelineGraph($scopes);
        $data   = [];

        $candidates = array_values(array_filter(
            $graph->getUpstreamEntities($contributor),
            fn(string $scope) => in_array($scopes[$scope]['type'] ?? null, ['Base', 'Hierarchy'], true)
                && !(!empty($scopes[$scope]['primaryEntityId']) && in_array($scopes[$scope]['role'] ?? null, ['contributor', 'changeRequest'], true))
        ));

        $original = (string)($uiRecord->originalLinkEntityId ?? '');
        if (!in_array($original, $candidates, true)) {
            $roots    = array_values(array_filter($candidates, fn(string $scope) => !$graph->hasIncomingPipeline($scope)));
            $original = count($roots) === 1 ? $roots[0] : '';

            $data['originalLinkEntityId']   = $original !== '' ? $original : null;
            $data['originalLinkEntityName'] = $original !== '' ? $this->getEntityManager()->getEntity('Entity', $original)?->get('name') : null;
        }

        $resolvedOptions = array_column($this->getResolvedLinkFields($contributor), 'id');
        $resolved        = (string)($uiRecord->resolvedLinkField ?? '');
        if (!in_array($resolved, $resolvedOptions, true)) {
            $resolved = count($resolvedOptions) === 1 ? $resolvedOptions[0] : '';

            $data['resolvedLinkField'] = $resolved !== '' ? $resolved : null;
        }

        $sourceLink = !empty($uiRecord->sourceLinkField) ? (string)$uiRecord->sourceLinkField : null;
        if ($original !== '' && $resolved !== '') {
            $masterEntity      = $this->getMetadata()->get(['entityDefs', $contributor, 'links', $resolved, 'entity']);
            $linkedContributor = !empty($masterEntity) ? $graph->getContributorEntity($masterEntity) : null;

            if (!empty($linkedContributor)) {
                $sourceOptions = array_column(
                    $this->getLinkFieldOptions($original, fn(string $target) => in_array($scopes[$target]['type'] ?? null, ['Base', 'Hierarchy'], true) && count($graph->findPaths($target, $linkedContributor)) > 0),
                    'id'
                );

                if ($sourceLink !== null && !in_array($sourceLink, $sourceOptions, true)) {
                    $sourceLink = null;
                }

                if ($sourceLink === null && count($graph->findPaths($original, $linkedContributor)) === 0 && count($sourceOptions) === 1) {
                    $sourceLink = $sourceOptions[0];
                }
            }
        }

        if ($sourceLink !== (!empty($uiRecord->sourceLinkField) ? (string)$uiRecord->sourceLinkField : null)) {
            $data['sourceLinkField'] = $sourceLink;
        }

        return $data;
    }

    public function resolveViaJob(Entity $linkResolution): string
    {
        if (!$this->getAcl()->check('LinkResolution', 'edit')) {
            throw new Forbidden();
        }

        $job = $this->getEntityManager()->getEntity('Job');
        $job->set([
            'name'        => 'Resolve links [' . $linkResolution->get('name') . ']',
            'type'        => 'ResolveLinks',
            'status'      => 'Pending',
            'priority'    => 100,
            'ownerUserId' => $this->getUser()->id,
            'executeTime' => (new \DateTime())->format('Y-m-d H:i:s'),
            'payload'     => ['linkResolutionId' => $linkResolution->get('id')],
        ]);
        $this->getEntityManager()->saveEntity($job);

        return (string)$job->get('id');
    }

    public function getDefinition(string $linkResolutionId): ?array
    {
        return $this->getMetadata()->get(['app', 'linkResolutions', $linkResolutionId]);
    }

    public function resolveRecords(array $definition, array $ids): int
    {
        $count = 0;
        foreach ($ids as $id) {
            $contributor = $this->getEntityManager()->getEntity($definition['contributorEntity'], $id);
            if (empty($contributor)) {
                continue;
            }

            $this->applyDefinition($definition, $contributor);
            $count++;
        }

        return $count;
    }

    public function resolveContributorRecord(Entity $contributor, ?string $linkResolutionId = null): bool
    {
        $definitions = $this->getContributorDefinitions($contributor->getEntityName(), $linkResolutionId);

        foreach ($definitions as $definition) {
            $this->applyDefinition($definition, $contributor);
        }

        return !empty($definitions);
    }

    public function resolveRecordLinksById(string $entityName, string $id): void
    {
        if (empty($this->getMetadata()->get(['scopes', $entityName, 'linkResolutionContributorOf']))) {
            throw new BadRequest(sprintf($this->container->get('language')->translate('contributorEntityInvalid', 'exceptions', 'LinkResolution'), $entityName));
        }

        $contributor = $this->getEntityManager()->getRepository($entityName)->get($id);
        if (empty($contributor)) {
            throw new NotFound();
        }

        if (!$this->getUser()->isAdmin() && !$this->getAcl()->check($contributor, 'edit')) {
            throw new Forbidden();
        }

        $this->resolveContributorRecord($contributor);
    }

    public function resolveFromOriginal(Entity $original): void
    {
        foreach ($this->getDefinitions('linkResolutionOriginalOf', $original->getEntityName()) as $definition) {
            $contributor = $this->walkForward($original, $definition['backPath']);
            if (!empty($contributor)) {
                $this->applyDefinition($definition, $contributor, $original);
            }
        }
    }

    public function resolveForLinkedContributor(Entity $linked): void
    {
        foreach ($this->getDefinitions('linkResolutionLinkedOf', $linked->getEntityName()) as $definition) {
            $start = $this->walkBack($linked, $definition['forwardPath']);
            if (empty($start)) {
                continue;
            }

            if ($definition['sourceLinkField'] === null) {
                $contributor = $this->walkForward($start, $definition['backPath']);
                if (!empty($contributor)) {
                    $this->applyDefinition($definition, $contributor, $start);
                }
                continue;
            }

            $contributors = $this->getEntityManager()->getRepository($definition['contributorEntity'])
                ->where([$definition['originalLinkField'] . 'Id' => $start->get('id')])
                ->find();

            foreach ($contributors as $contributor) {
                $this->applyDefinition($definition, $contributor);
            }
        }
    }

    public function clearForRemovedMaster(Entity $master): void
    {
        foreach ($this->getDefinitions('linkResolutionMasterOf', $master->getEntityName()) as $definition) {
            $contributors = $this->getEntityManager()->getRepository($definition['contributorEntity'])
                ->where([$definition['resolvedLinkField'] . 'Id' => $master->get('id')])
                ->find();

            foreach ($contributors as $contributor) {
                $contributor->setFetched($definition['resolvedLinkField'] . 'Id', $master->get('id'));
                $contributor->set($definition['resolvedLinkField'] . 'Id', null);
                $this->getEntityManager()->saveEntity($contributor);
            }
        }
    }

    public function hasUnresolvedLinks(Entity $contributor): bool
    {
        foreach ($this->getDefinitions('linkResolutionContributorOf', $contributor->getEntityName()) as $definition) {
            if (!empty($contributor->get($definition['originalLinkField'] . 'Id')) && empty($contributor->get($definition['resolvedLinkField'] . 'Id'))) {
                return true;
            }
        }

        return false;
    }

    public function previewLinks(Entity $sourceRecord, string $targetEntity): array
    {
        $result = [];

        foreach ($this->getDefinitions('linkResolutionContributorOf', $targetEntity) as $definition) {
            $sourcePath = array_slice($definition['backPath'], 0, -1);
            if (empty($sourcePath) || end($sourcePath) !== $sourceRecord->getEntityName()) {
                continue;
            }

            $original = $this->walkBack($sourceRecord, $sourcePath);
            if (empty($original)) {
                continue;
            }

            $links = $this->calculateLinks($definition, $original);

            $master = !empty($links['linked']?->get('masterRecordId'))
                ? $this->getEntityManager()->getEntity($definition['masterEntity'], $links['linked']->get('masterRecordId'))
                : null;

            $result = array_merge(
                $result,
                $this->buildLinkPreview($definition['originalLinkField'], $links['originalRecord']),
                $this->buildLinkPreview($definition['resolvedLinkField'], $master)
            );
        }

        return $result;
    }

    protected function buildLinkPreview(string $field, ?Entity $record): array
    {
        if (empty($record) || !$this->getAcl()->check($record, 'read')) {
            return [$field . 'Id' => null, $field . 'Name' => null];
        }

        $nameField = $this->getMetadata()->get(['scopes', $record->getEntityName(), 'nameField']) ?? 'name';

        return [$field . 'Id' => $record->get('id'), $field . 'Name' => $record->get($nameField)];
    }

    protected function calculateLinks(array $definition, Entity $original): array
    {
        if ($definition['sourceLinkField'] !== null) {
            $originalId     = $original->get($definition['sourceLinkField'] . 'Id');
            $originalRecord = null;
            $linked         = null;
            if (!empty($originalId)) {
                $originalRecord = $this->getEntityManager()->getEntity($definition['forwardPath'][0], $originalId);
                $linked         = !empty($originalRecord) ? $this->walkForward($originalRecord, $definition['forwardPath']) : null;
            }
        } else {
            $linked         = $this->walkForward($original, $definition['forwardPath']);
            $originalRecord = $linked;
            $originalId     = $linked?->get('id');
        }

        return ['originalId' => $originalId, 'originalRecord' => $originalRecord, 'linked' => $linked];
    }

    protected function applyDefinition(array $definition, Entity $contributor, ?Entity $original = null): void
    {
        $original ??= $this->walkBack($contributor, $definition['backPath']);
        if (empty($original)) {
            return;
        }

        $links = $this->calculateLinks($definition, $original);

        $contributor->set($definition['originalLinkField'] . 'Id', $links['originalId']);
        $contributor->set($definition['resolvedLinkField'] . 'Id', $links['linked']?->get('masterRecordId'));

        if ($contributor->isAttributeChanged($definition['originalLinkField'] . 'Id') || $contributor->isAttributeChanged($definition['resolvedLinkField'] . 'Id')) {
            $this->getEntityManager()->saveEntity($contributor);
        }
    }

    protected function walkForward(Entity $record, array $path): ?Entity
    {
        for ($i = 1; $i < count($path); $i++) {
            $id = $record->get(PipelineGraph::getTargetField($path[$i]) . 'Id');
            if (empty($id)) {
                return null;
            }

            $record = $this->getEntityManager()->getEntity($path[$i], $id);
            if (empty($record)) {
                return null;
            }
        }

        return $record;
    }

    protected function walkBack(Entity $record, array $path): ?Entity
    {
        for ($i = count($path) - 1; $i > 0; $i--) {
            $record = $this->getEntityManager()->getRepository($path[$i - 1])
                ->where([PipelineGraph::getTargetField($path[$i]) . 'Id' => $record->get('id')])
                ->findOne();

            if (empty($record)) {
                return null;
            }
        }

        return $record;
    }

    protected function getContributorDefinitions(string $entityName, ?string $linkResolutionId): array
    {
        $result = [];
        foreach ($this->getMetadata()->get(['scopes', $entityName, 'linkResolutionContributorOf'], []) as $id) {
            if (!empty($linkResolutionId) && $id !== $linkResolutionId) {
                continue;
            }

            $definition = $this->getDefinition($id);
            if (!empty($definition)) {
                $result[] = $definition;
            }
        }

        return $result;
    }

    protected function getDefinitions(string $scopeKey, string $entityName): array
    {
        $result = [];
        foreach ($this->getMetadata()->get(['scopes', $entityName, $scopeKey], []) as $id) {
            $definition = $this->getDefinition($id);
            if (!empty($definition)) {
                $result[] = $definition;
            }
        }

        return $result;
    }

    protected function getLinkFieldOptions(string $entityName, callable $isTargetAllowed): array
    {
        if ($entityName === '') {
            return [];
        }

        if (empty($this->getMetadata()->get(['scopes', $entityName]))) {
            throw new NotFound();
        }

        $items = [];
        foreach ($this->getMetadata()->get(['entityDefs', $entityName, 'links'], []) as $name => $linkDefs) {
            $fieldDefs = $this->getMetadata()->get(['entityDefs', $entityName, 'fields', $name], []);
            $target    = $linkDefs['entity'] ?? null;

            if (($linkDefs['type'] ?? null) !== 'belongsTo'
                || ($fieldDefs['type'] ?? null) !== 'link'
                || !empty($fieldDefs['readOnly'])
                || empty($target)
                || !$isTargetAllowed($target)) {
                continue;
            }

            $label = $this->container->get('language')->translate($name, 'fields', $entityName);

            $items[] = ['id' => $name, 'name' => $label];
        }

        usort($items, fn(array $a, array $b) => strcmp($a['name'], $b['name']));

        return $items;
    }

    protected function checkReadAccess(): void
    {
        if (!$this->getAcl()->check('LinkResolution', 'read')) {
            throw new Forbidden();
        }
    }
}
