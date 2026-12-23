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

use Atro\Core\DataManager;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\LinkResolution\Definition;
use Atro\Core\LinkResolution\Exceptions\InvalidDefinition;
use Atro\Core\Templates\Repositories\Base;
use Atro\Core\Utils\Util;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\Entity;

class LinkResolution extends Base
{
    protected function beforeSave(Entity $entity, array $options = [])
    {
        parent::beforeSave($entity, $options);

        if (!$entity->isNew() && !$this->isConfigurationChanged($entity)) {
            return;
        }

        $sourceLinkField = $entity->get('sourceLinkField');
        if ($sourceLinkField === '') {
            $entity->set('sourceLinkField', null);
        }

        try {
            $definition = Definition::build(
                [
                    'contributorEntityId'  => $entity->get('contributorEntityId'),
                    'originalLinkEntityId' => $entity->get('originalLinkEntityId'),
                    'sourceLinkField'      => $entity->get('sourceLinkField'),
                    'resolvedLinkField'    => $entity->get('resolvedLinkField'),
                ],
                $this->getMetadata()->get('scopes', []),
                $this->getMetadata()->get('entityDefs', [])
            );
        } catch (InvalidDefinition $e) {
            throw new BadRequest(vsprintf($this->translateException($e->getKey()), $e->getArguments()));
        }

        $entity->set('originalLinkField', $definition['originalLinkField']);
        $entity->set('originalLinkTargetEntity', $definition['originalLinkTargetEntity']);

        $entity->set('hash', md5($definition['contributorEntity'] . '|' . $definition['resolvedLinkField']));

        $where = ['hash' => $entity->get('hash')];
        if (!$entity->isNew()) {
            $where['id!='] = $entity->get('id');
        }

        if (!empty($this->where($where)->findOne())) {
            throw new BadRequest($this->translateException('linkResolutionAlreadyExists'));
        }

        if (empty($entity->get('name'))) {
            $entity->set('name', $definition['contributorEntity'] . ' / ' . $definition['resolvedLinkField']);
        }

        $this->createOriginalLinkColumn($definition['contributorEntity'], $definition['originalLinkField']);
    }

    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        if ($entity->isNew() || $this->isConfigurationChanged($entity)) {
            $this->getDataManager()->clearCache();
            $this->container->get('serviceFactory')->create('LinkResolution')->resolveViaJob($entity);
        }
    }

    protected function afterRestore($entity)
    {
        parent::afterRestore($entity);

        $this->getDataManager()->clearCache();
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $this->getDataManager()->clearCache();
    }

    protected function createOriginalLinkColumn(string $contributorEntity, string $originalLinkField): void
    {
        $table  = Util::toUnderScore(lcfirst($contributorEntity));
        $column = Util::toUnderScore($originalLinkField) . '_id';
        $index  = 'idx_' . $table . '_' . $column;

        try {
            $schemaManager = $this->getDbal()->createSchemaManager();

            if (!$schemaManager->tablesExist([$table])) {
                throw new \RuntimeException("Table '{$table}' does not exist.");
            }

            if (!isset($schemaManager->listTableColumns($table)[$column])) {
                $this->getDbal()->executeStatement("ALTER TABLE {$table} ADD {$column} VARCHAR(36) DEFAULT NULL");
            }

            if (!isset($schemaManager->listTableIndexes($table)[$index])) {
                $this->getDbal()->executeStatement("CREATE INDEX " . strtoupper($index) . " ON {$table} ({$column}, deleted)");
            }
        } catch (\Throwable $e) {
            throw new BadRequest(sprintf($this->translateException('originalLinkColumnCreationFailed'), $column, $table, $e->getMessage()));
        }
    }

    protected function isConfigurationChanged(Entity $entity): bool
    {
        foreach (['contributorEntityId', 'originalLinkEntityId', 'sourceLinkField', 'resolvedLinkField'] as $attribute) {
            if ($entity->isAttributeChanged($attribute)) {
                return true;
            }
        }

        return false;
    }

    protected function getDataManager(): DataManager
    {
        return $this->container->get('dataManager');
    }

    public function getContributorIdsPage(array $definition, int $offset, int $limit): array
    {
        return $this->getDbal()->createQueryBuilder()
            ->select('id')
            ->from(Util::toUnderScore(lcfirst($definition['contributorEntity'])))
            ->where('deleted = :false')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->orderBy('id', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->fetchFirstColumn();
    }
}
