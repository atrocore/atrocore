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

namespace Atro\Core\MatchingRuleType;

use Atro\Core\AttributeFieldConverter;
use Atro\Core\Container;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\Metadata;
use Atro\Core\Utils\Util;
use Doctrine\DBAL\Connection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

abstract class AbstractRuleType
{
    protected Entity $settings;

    protected array $attributeColumns = [];

    public function __construct(private readonly Container $container)
    {
    }

    abstract public static function getSupportedFieldTypes(): array;

    protected function getContainer(): Container
    {
        return $this->container;
    }

    protected function getConnection(): Connection
    {
        return $this->container->get('connection');
    }

    protected function getConfig(): Config
    {
        return $this->container->get('config');
    }

    protected function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    protected function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }

    protected function getAttributeValueColumn(string $type): string
    {
        return $this->container->get(AttributeFieldConverter::class)->getFieldType($type)->getValueColumn();
    }

    protected function getAttributeColumn(string $entityName, string $attributeId, ?string $field = null): ?string
    {
        $key = "{$entityName}_{$attributeId}_{$field}";
        if (array_key_exists($key, $this->attributeColumns)) {
            return $this->attributeColumns[$key];
        }

        $row = $this->getEntityManager()->getRepository('Attribute')->getAttributesByIds([$attributeId])[0] ?? null;
        if (empty($row)) {
            return $this->attributeColumns[$key] = null;
        }

        $fieldType = $this->container->get(AttributeFieldConverter::class)->getFieldType($row['type']);
        $column = $fieldType->getValueColumn();

        if (!empty($field)) {
            $entity = $this->getEntityManager()->getRepository($entityName)->get();
            $attributesDefs = [];
            $fieldType->convert($entity, $row, $attributesDefs, true);
            $column = $entity->fields[$field]['column'] ?? $entity->fields[$field . 'Id']['column'] ?? $column;
        }

        return $this->attributeColumns[$key] = $column;
    }

    protected function loadAttributeRawValue(string $entityName, string $entityId, string $attributeId, ?string $field = null): mixed
    {
        $col = $this->getAttributeColumn($entityName, $attributeId, $field);
        if ($col === null) {
            return null;
        }

        $tableName = Util::toUnderScore(lcfirst($entityName));

        return $this->getConnection()->createQueryBuilder()
            ->select("av.{$col}")
            ->from("{$tableName}_attribute_value", 'av')
            ->where("av.{$tableName}_id = :entityId")
            ->andWhere('av.attribute_id = :attrId')
            ->setParameter('entityId', $entityId)
            ->setParameter('attrId', $attributeId)
            ->fetchOne();
    }
}
