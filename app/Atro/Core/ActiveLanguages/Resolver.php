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

namespace Atro\Core\ActiveLanguages;

use Atro\Core\AttributeFieldConverter;
use Atro\Core\Container;
use Atro\Core\Utils\Metadata;
use Atro\Core\Utils\Util;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\IEntity;

class Resolver
{
    private ?array $languages = null;

    private array $preloaded = [];

    public function __construct(private readonly Container $container)
    {
    }

    public function isEnabled(string $entityName): bool
    {
        return !empty($this->getMetadata()->get(['scopes', $entityName, 'hasActiveLanguages']));
    }

    public function getInactiveValueNames(array $fieldsDefs, array $activeLanguages): array
    {
        $names = [];
        foreach ($fieldsDefs as $field => $defs) {
            if (empty($defs['multilangLocale']) || in_array($defs['multilangLocale'], $activeLanguages, true)) {
                continue;
            }

            foreach (AttributeFieldConverter::getValueSuffixes($defs['type'] ?? null) as $suffix) {
                $names[] = $field . $suffix;
            }
        }

        return $names;
    }

    public function getLinkPath(string $entityName): array
    {
        $path = (string)$this->getMetadata()->get(['scopes', $entityName, 'activeLanguagesLink']);

        return $path === '' ? [] : explode('.', $path);
    }

    public function getLinkPathOptions(string $entityName): array
    {
        $paths = [];
        foreach ($this->getLinkedEntities($entityName) as $link => $linkedEntity) {
            if ($linkedEntity === 'Language') {
                $paths[] = $link;
                continue;
            }

            if ($linkedEntity === $entityName) {
                continue;
            }

            foreach ($this->getLinkedEntities($linkedEntity) as $nestedLink => $nestedEntity) {
                if ($nestedEntity === 'Language') {
                    $paths[] = $link . '.' . $nestedLink;
                }
            }
        }

        return $paths;
    }

    public function isValidLinkPath(string $entityName, string $path): bool
    {
        return in_array($path, $this->getLinkPathOptions($entityName), true);
    }

    public function getFirstLinkInputKeys(string $entityName): array
    {
        $first = $this->getLinkPath($entityName)[0] ?? null;

        return $first === null ? [] : [$first . 'Ids', $first . 'Id'];
    }

    public function resolve(Entity $entity): array
    {
        if (!$this->isEnabled($entity->getEntityName())) {
            return [];
        }

        $relatedIds = $this->getLoadedRelatedIds($entity);
        if ($relatedIds !== null) {
            return $this->resolveForRelatedIds($entity->getEntityName(), $relatedIds);
        }

        if ($entity->isNew()) {
            return $this->toCodes([]);
        }

        $preloaded = $this->takePreloaded($entity->getEntityName(), (string)$entity->get('id'));
        if ($preloaded !== null) {
            return $preloaded;
        }

        return $this->resolveMany($entity->getEntityName(), [$entity->get('id')])[$entity->get('id')];
    }

    public function preload(EntityCollection $collection): void
    {
        $entityName = $collection->getEntityName();
        if (!$this->isEnabled($entityName) || empty($this->getLinkPath($entityName))) {
            return;
        }

        $recordIds = [];
        foreach ($collection as $entity) {
            if (!$entity->isNew() && $this->getLoadedRelatedIds($entity) === null) {
                $recordIds[] = (string)$entity->get('id');
            }
        }

        if (count($recordIds) < 2) {
            return;
        }

        foreach ($this->resolveMany($entityName, $recordIds) as $recordId => $codes) {
            $this->preloaded[$entityName][$recordId] = $codes;
        }
    }

    private function takePreloaded(string $entityName, string $recordId): ?array
    {
        if (!isset($this->preloaded[$entityName][$recordId])) {
            return null;
        }

        $codes = $this->preloaded[$entityName][$recordId];
        unset($this->preloaded[$entityName][$recordId]);

        return $codes;
    }

    public function resolveMany(string $entityName, array $recordIds): array
    {
        $path = $this->getLinkPath($entityName);
        $result = array_fill_keys($recordIds, $this->toCodes([]));
        if (empty($path) || empty($recordIds)) {
            return $result;
        }

        $relatedByRecord = $this->fetchRelatedIds($entityName, $path[0], $recordIds);
        if (count($path) === 1) {
            foreach ($relatedByRecord as $recordId => $languageIds) {
                $result[$recordId] = $this->toCodes($languageIds);
            }

            return $result;
        }

        $targetEntity = $this->getLinkedEntity($entityName, $path[0]);
        $allRelatedIds = array_values(array_unique(array_merge([], ...array_values($relatedByRecord))));
        $languagesByRelated = $this->fetchRelatedIds($targetEntity, $path[1], $allRelatedIds);
        foreach ($relatedByRecord as $recordId => $relatedIds) {
            $languageIds = [];
            foreach ($relatedIds as $relatedId) {
                $languageIds = array_merge($languageIds, $languagesByRelated[$relatedId] ?? []);
            }
            $result[$recordId] = $this->toCodes($languageIds);
        }

        return $result;
    }

    public function resolveForRelatedIds(string $entityName, array $relatedIds): array
    {
        $path = $this->getLinkPath($entityName);
        if (empty($path) || empty($relatedIds)) {
            return $this->toCodes([]);
        }

        if (count($path) === 1) {
            return $this->toCodes($relatedIds);
        }

        $targetEntity = $this->getLinkedEntity($entityName, $path[0]);
        $languageIds = [];
        foreach ($this->fetchRelatedIds($targetEntity, $path[1], array_values($relatedIds)) as $ids) {
            $languageIds = array_merge($languageIds, $ids);
        }

        return $this->toCodes($languageIds);
    }

    public function getLoadedRelatedIds(Entity $entity): ?array
    {
        $first = $this->getLinkPath($entity->getEntityName())[0] ?? null;
        if ($first === null) {
            return null;
        }

        if ($entity->has($first . 'Ids')) {
            return array_values(array_filter((array)$entity->get($first . 'Ids')));
        }

        if ($entity->has($first . 'Id')) {
            return array_values(array_filter([$entity->get($first . 'Id')]));
        }

        return null;
    }

    private function fetchRelatedIds(string $entityName, string $link, array $ids): array
    {
        $relation = $this->getEntityManager()->getMetadata()->get($entityName, ['relations', $link]);
        if (empty($relation['type']) || empty($ids)) {
            return [];
        }

        $queryBuilder = $this->getConnection()->createQueryBuilder();

        switch ($relation['type']) {
            case IEntity::MANY_MANY:
                $nearKey = Util::toUnderScore($relation['midKeys'][0]);
                $farKey = Util::toUnderScore($relation['midKeys'][1]);
                $queryBuilder
                    ->select("$nearKey AS record_id", "$farKey AS related_id")
                    ->from(Util::toUnderScore($relation['relationName']))
                    ->where("$nearKey IN (:ids)");
                break;
            case IEntity::BELONGS_TO:
                $key = Util::toUnderScore($relation['key'] ?? ($link . 'Id'));
                $queryBuilder
                    ->select('id AS record_id', "$key AS related_id")
                    ->from(Util::toUnderScore($entityName))
                    ->where('id IN (:ids)')
                    ->andWhere("$key IS NOT NULL");
                break;
            case IEntity::HAS_MANY:
            case IEntity::HAS_ONE:
                $foreignKey = Util::toUnderScore($relation['foreignKey'] ?? (lcfirst($entityName) . 'Id'));
                $queryBuilder
                    ->select("$foreignKey AS record_id", 'id AS related_id')
                    ->from(Util::toUnderScore($relation['entity']))
                    ->where("$foreignKey IN (:ids)");
                break;
            default:
                return [];
        }

        $rows = $queryBuilder
            ->andWhere('deleted = :false')
            ->setParameter('ids', array_values($ids), Connection::PARAM_STR_ARRAY)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $result[$row['record_id']][] = $row['related_id'];
        }

        return $result;
    }

    private function getLinkedEntity(string $entityName, string $link): string
    {
        return (string)$this->getMetadata()->get(['entityDefs', $entityName, 'links', $link, 'entity']);
    }

    private function getLinkedEntities(string $entityName): array
    {
        $result = [];
        foreach ($this->getMetadata()->get(['entityDefs', $entityName, 'links'], []) as $link => $defs) {
            if (empty($defs['entity']) || !empty($defs['disabled']) || !in_array($defs['type'] ?? '', ['belongsTo', 'hasMany', 'hasOne'], true)) {
                continue;
            }

            $result[$link] = $defs['entity'];
        }

        return $result;
    }

    private function toCodes(array $languageIds): array
    {
        $languages = $this->getLanguages();
        $codes = [$languages['main']];
        foreach ($languages['codes'] as $id => $code) {
            if (in_array($id, $languageIds, true) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return array_values(array_filter($codes));
    }

    private function getLanguages(): array
    {
        if ($this->languages === null) {
            $this->languages = ['main' => '', 'codes' => []];
            foreach ($this->getEntityManager()->getRepository('Language')->find() as $language) {
                $this->languages['codes'][$language->get('id')] = $language->get('code');
                if ($language->get('role') === 'main') {
                    $this->languages['main'] = $language->get('code');
                }
            }
        }

        return $this->languages;
    }

    private function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }

    private function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    private function getConnection(): Connection
    {
        return $this->container->get('connection');
    }
}
