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

namespace Atro\Repositories;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Templates\Repositories\Base;
use Atro\Core\Utils\Util;
use Atro\Entities\Matching as MatchingEntity;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\Entity;
use Espo\ORM\Entity as OrmEntity;

class Matching extends Base
{
    public static function prepareFieldName(string $entityName, string $type): string
    {
        $suffix = $type === 'duplicate' ? 'D2D' : 'C2M';

        return ucfirst($entityName) . ucfirst(strtolower($suffix));
    }

    public function activate(string $id): void
    {
        $matching = $this->get($id);
        $matching->set('isActive', true);
        $this->getEntityManager()->saveEntity($matching);
    }

    public function deactivate(string $id): void
    {
        $matching = $this->get($id);
        $matching->set('isActive', false);
        $this->getEntityManager()->saveEntity($matching);
    }

    protected function beforeSave(OrmEntity $entity, array $options = []): void
    {
        if ($entity->isAttributeChanged('entity') && $entity->get('type') === 'duplicate') {
            $entity->set('masterEntity', $entity->get('entity'));
        }

        if ($entity->get('type') === 'masterRecord' && ($entity->isNew() || $entity->isAttributeChanged('entity'))) {
            $scopeDefs = $this->getMetadata()->get("scopes.{$entity->get('entity')}") ?? [];
            if (empty($scopeDefs['primaryEntityId']) || ($scopeDefs['role'] ?? null) !== 'contributor') {
                throw new BadRequest(
                    sprintf(
                        $this->getLanguage()->translate('masterRecordEntityInvalid', 'exceptions', 'Matching'),
                        (string)$entity->get('entity')
                    )
                );
            }
        }

        if ($entity->isNew()) {
            if ($entity->get('type') === 'duplicate') {
                $entity->set('masterEntity', $entity->get('entity'));
            } elseif ($entity->get('type') === 'masterRecord') {
                $entity->set('masterEntity', $this->getMetadata()->get("scopes.{$entity->get('entity')}.primaryEntityId"));
            }

            $consolidation = $this->getEntityManager()->getRepository('Consolidation')->getByEntityName($entity->get('masterEntity'));
            if (!empty($consolidation) && $consolidation->get('grouping') === 'byKey') {
                throw new BadRequest(
                    sprintf(
                        $this->getLanguage()->translate('matchingNotAllowedForKeyGrouping', 'exceptions', 'Matching'),
                        (string)$entity->get('masterEntity')
                    )
                );
            }

            $exists = $this->where([
                'entity' => $entity->get('entity'),
                'type'   => $entity->get('type')
            ])->findOne();

            if (!empty($exists)) {
                throw new BadRequest(
                    sprintf(
                        $this->getLanguage()->translate('matchingAlreadyExists', 'exceptions', 'Matching'),
                        $this->getLanguage()->translateOption($entity->get('type'), 'type', 'Matching'),
                        $entity->get('entity')
                    )
                );
            }
        }

        if (!$entity->isNew() && $entity->isAttributeChanged('isActive') && !empty($entity->get('isActive'))) {
            if (!$this->getEntityManager()->getRepository('MatchingRule')->hasNotEmptyRules($entity->id)) {
                throw new BadRequest($this->getLanguage()->translate('noRules', 'exceptions', 'Matching'));
            }

            if (!$this->getEntityManager()->getRepository('BlockingRule')->hasNotEmptyRules($entity->id)) {
                throw new BadRequest($this->getLanguage()->translate('noBlockingRules', 'exceptions', 'Matching'));
            }
        }

        parent::beforeSave($entity, $options);
    }

    /**
     * @param MatchingEntity $entity
     * @param array          $options
     *
     * @return void
     */
    protected function afterSave(OrmEntity $entity, array $options = []): void
    {
        parent::afterSave($entity, $options);

        if ($entity->isNew()) {
            $this->rebuild();
        }

        if (!$entity->isNew() && $entity->isAttributeChanged('isActive')) {
            $this->container->get('dataManager')->clearCache();

            if (empty($entity->get('isActive'))) {
                $this->getEntityManager()->getRepository('Job')->cancelMatchingJobs($entity->id);
            }
        }

        if (
            $entity->isAttributeChanged('minimumScore')
            || $entity->isAttributeChanged('isActive')
            || $entity->isAttributeChanged('matchedRecordsMax')
            || $entity->isAttributeChanged('blockingOperator')
        ) {
            if (!empty($entity->get('isActive'))) {
                $this->unmarkAllMatchingSearched($entity);
            }
        }
    }

    /**
     * @param MatchingEntity $entity
     * @param array          $options
     *
     * @return void
     */
    protected function afterRestore($entity)
    {
        parent::afterRestore($entity);

        $this->container->get('dataManager')->clearCache();
    }

    protected function afterRemove(OrmEntity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $this->getEntityManager()->getRepository('Job')->cancelMatchingJobs($entity->id);

        foreach ($entity->get('blockingRules') ?? [] as $rule) {
            $this->getEntityManager()->removeEntity($rule, ['removeWithMatching' => true]);
        }

        foreach ($entity->get('matchingRules') ?? [] as $rule) {
            $this->getEntityManager()->removeEntity($rule, ['removeWithMatching' => true]);
        }

        $this->rebuild();
    }

    public function markMatchingSearched(MatchingEntity $matching, string $entityName, string $entityId, string $matchedAt, bool $onlyIfAlreadySearched = false): void
    {
        $conn = $this->getDbal();
        $column = Util::toUnderScore(self::prepareFieldName($matching->get('entity'), $matching->get('type')));

        $qb = $conn->createQueryBuilder()
            ->update($conn->quoteIdentifier(Util::toUnderScore(lcfirst($entityName))))
            ->set($column, ':matchedAt')
            ->where('id = :id')
            ->setParameter('id', $entityId)
            ->setParameter('matchedAt', $matchedAt);

        if ($onlyIfAlreadySearched) {
            $qb->andWhere("$column IS NOT NULL");
        }

        $qb->executeQuery();
    }

    public function isMatchingSearchedForStaging(MatchingEntity $matching, Entity $entity): bool
    {
        $conn = $this->getEntityManager()->getDbal();

        $column = Util::toUnderScore(self::prepareFieldName($matching->get('entity'), $matching->get('type')));

        $res = $conn->createQueryBuilder()
            ->select("id, $column as val")
            ->from($conn->quoteIdentifier(Util::toUnderScore(lcfirst($matching->get('entity')))))
            ->where('id=:id')
            ->setParameter('id', $entity->id)
            ->fetchAssociative();

        return !empty($res['val']);
    }

    public function unmarkAllMatchingSearched(MatchingEntity $matching): void
    {
        $conn = $this->getEntityManager()->getDbal();

        $column = Util::toUnderScore(self::prepareFieldName($matching->get('entity'), $matching->get('type')));
        $conn->createQueryBuilder()
            ->update($conn->quoteIdentifier(Util::toUnderScore(lcfirst($matching->get('entity')))))
            ->set($column, ':null')
            ->where("$column IS NOT NULL")
            ->andWhere("deleted=:false")
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('null', null, ParameterType::NULL)
            ->executeQuery();
    }

    public function unmarkMatchingSearchedForEntity(MatchingEntity $matching, Entity $entity): void
    {
        $conn = $this->getEntityManager()->getDbal();

        $column = Util::toUnderScore(self::prepareFieldName($matching->get('entity'), $matching->get('type')));
        $conn->createQueryBuilder()
            ->update($conn->quoteIdentifier(Util::toUnderScore(lcfirst($entity->getEntityName()))))
            ->set($column, ':null')
            ->where('id = :id')
            ->setParameter('id', $entity->id)
            ->setParameter('null', null, ParameterType::NULL)
            ->executeQuery();

        $jobEntity = $this->getEntityManager()->getEntity('Job');
        $jobEntity->set([
            'name'     => "Find matches for {$entity->getEntityName()}: {$entity->get('name')}",
            'type'     => 'FindMatchesForRecord',
            'status'   => 'Pending',
            'priority' => 25,
            'payload'  => [
                'matching'   => $matching->toPayload(),
                'entityName' => $entity->getEntityName(),
                'entityId'   => $entity->id,
            ],
        ]);
        $this->getEntityManager()->saveEntity($jobEntity);
    }

    public function getRecordData(MatchingEntity $matching, string $id): array
    {
        $conn = $this->getEntityManager()->getDbal();

        $row = $conn->createQueryBuilder()
            ->select('*')
            ->from($conn->quoteIdentifier(Util::toUnderScore(lcfirst($matching->get('masterEntity')))))
            ->where('id = :id')
            ->setParameter('id', $id)
            ->fetchAssociative();

        return empty($row) ? [] : Util::arrayKeysToCamelCase($row);
    }

    public function findPossibleMatchesForEntity(MatchingEntity $matching, Entity $entity): array
    {
        $conn = $this->getEntityManager()->getDbal();

        $table = Util::toUnderScore(lcfirst($matching->get('masterEntity')));

        $alias = 'mt';

        $qb = $conn->createQueryBuilder();

        $qb
            ->select("{$alias}.*")
            ->from($conn->quoteIdentifier($table), $alias)
            ->where("{$alias}.deleted=:false")
            ->setParameter('false', false, ParameterType::BOOLEAN);

        if ($matching->get('masterEntity') === $matching->get('entity')) {
            $qb
                ->andWhere("{$alias}.id != :id")
                ->setParameter('id', $entity->get('id'));
        }
        $rulesParts = [];
        foreach ($matching->get('blockingRules') ?? [] as $rule) {
            $sqlPart = $rule->prepareSqlPart($qb, $entity);
            if (!empty($sqlPart)) {
                $rulesParts[] = $sqlPart;
            }
        }

        if (empty($rulesParts)) {
            return [];
        }

        $qb->andWhere(implode($matching->get('blockingOperator') === 'and' ? ' AND ' : ' OR ', $rulesParts));

        foreach ($matching->get('matchingRules') ?? [] as $rule) {
            $rule->prepareMatchSelect($qb, $entity);
        }

        return Util::arrayKeysToCamelCase($qb->fetchAllAssociative());
    }

    protected function rebuild(): void
    {
        $this->container->get('dataManager')->rebuild();
    }
}
