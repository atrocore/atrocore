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

namespace Atro\Core\AttributeFieldTypes;

use Atro\Core\Container;
use Atro\Core\SelectManagers\TableWhereBuilder;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\IdGenerator;
use Atro\Core\Utils\Language;
use Atro\Core\Utils\Util;
use Atro\Entities\User;
use Doctrine\DBAL\ParameterType;
use Atro\Core\SelectManagerFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\IEntity;

abstract class AbstractFieldType implements AttributeFieldTypeInterface
{
    protected string $column = 'varchar_value';

    protected Config $config;
    protected EntityManager $em;
    protected Language $language;
    protected mixed $selectManagerFactory;

    private array $cachedLocales = [];

    private ?array $cachedLanguages = null;

    public function __construct(Container $container)
    {
        $this->config               = $container->get('config');
        $this->em                   = $container->get('entityManager');
        $this->language             = $container->get('language');
        $this->selectManagerFactory = $container->get('selectManagerFactory');
    }

    protected function getSetting(array $row, string $field): mixed
    {
        $value = $row[Util::toUnderScore($field)] ?? null;
        if ($value === null) {
            return null;
        }

        switch ($field) {
            case 'options':
            case 'optionColors':
                return is_string($value) ? (@json_decode($value, true) ?? []) : (array)$value;
            case 'dropdown':
            case 'countBytesInsteadOfCharacters':
                return !empty($value);
            case 'maxLength':
            case 'selectPageSize':
                return (int)$value;
            case 'min':
            case 'max':
                return (float)$value;
        }

        return $value;
    }

    public function getWherePart(IEntity $entity, array $attribute, array &$item): void
    {
        $attributeId = $attribute['id'];

        $mainTableAlias = $this->em->getRepository($entity->getEntityName())
            ->getMapper()
            ->getQueryConverter()
            ->getMainTableAlias();

        if (in_array($item['type'], ['isLinked', 'isNotLinked'])) {
            // we select records that are linked or not linked with the attribute
            $operator       = $item['type'] === 'isLinked' ? 'EXISTS' : 'NOT EXISTS';
            $tableName      = Util::toUnderScore(lcfirst($entity->getEntityName()));
            $attributeAlias = IdGenerator::unsortableId();
            $aliasMiddle    = IdGenerator::unsortableId();
            $subQb          = $this->em->getDbal()->createQueryBuilder()
                ->select('1')
                ->from("{$tableName}_attribute_value", $aliasMiddle)
                ->join($aliasMiddle, 'attribute', $attributeAlias, "$aliasMiddle.attribute_id = $attributeAlias.id AND $attributeAlias.deleted = :false")
                ->where("$aliasMiddle.{$tableName}_id= $mainTableAlias.id")
                ->andWhere("$aliasMiddle.attribute_id= :{$attributeAlias}AttributeId")
                ->setParameter("{$attributeAlias}AttributeId", $attributeId)
                ->setParameter("false", false, ParameterType::BOOLEAN);

            $item = [
                'type'  => 'innerSql',
                'value' => [
                    'sql'        => "$operator ({$subQb->getSQL()})",
                    'parameters' => $subQb->getParameters(),
                ]

            ];
            return;
        }

        $tableName = Util::toUnderScore(lcfirst($entity->getEntityName()));
        $avAlias   = IdGenerator::unsortableId();

        $qb1 = $this->em->getDbal()->createQueryBuilder()
            ->select("$avAlias.{$tableName}_id")
            ->from("{$tableName}_attribute_value", $avAlias)
            ->where("$avAlias.attribute_id = :{$avAlias}AttributeId")
            ->setParameter("{$avAlias}AttributeId", $attributeId);

        $condition = $this->getTableWhereBuilder()->build($qb1, $avAlias, $this->convertWhere($entity, $attribute, $item));
        if ($condition !== null) {
            $qb1->andWhere($condition);
        }

        $operator = 'IN';
        if (isset($item['type']) && $item['type'] === 'arrayNoneOf') {
            $operator = 'NOT IN';
        }

        $item = [
            'type'  => 'innerSql',
            'value' => [
                "sql"        => "$mainTableAlias.id $operator ({$qb1->getSQL()})",
                "parameters" => $qb1->getParameters()
            ]
        ];

        if ($operator === 'NOT IN') {
            // we ensure that the results are also linked to the attributes
            $item = [
                'type'  => 'and',
                'value' => [
                    $item,
                    [
                        'type'        => 'isLinked',
                        'attribute'   => $attributeId,
                        'isAttribute' => true
                    ]
                ]
            ];
        }
    }

    public function getValueColumn(): string
    {
        return $this->column;
    }

    public function getSelectCost(array $row): int
    {
        return 2;
    }

    public function afterSelect(IEntity $entity, string $name, array $dataArr): void
    {
    }

    public function getForeignReference(array $row, array $locales): ?array
    {
        return null;
    }

    protected function getCachedCurrentLocale(): ?IEntity
    {
        $localeId = Language::detectLocale($this->config, $this->getUser()) ?? '';
        if (!array_key_exists($localeId, $this->cachedLocales)) {
            $this->cachedLocales[$localeId] = $localeId
                ? $this->em->getEntity('Locale', $localeId)
                : null;
        }

        return $this->cachedLocales[$localeId];
    }

    protected function getLanguageMap(): array
    {
        if ($this->cachedLanguages !== null) {
            return $this->cachedLanguages;
        }

        $this->cachedLanguages = [];
        if (!empty($this->config->get('isMultilangActive'))) {
            $referenceLanguages = $this->config->get('referenceData.Language', []);
            $codeToName         = [];
            foreach ($referenceLanguages as $v) {
                $codeToName[$v['code']] = $v['name'];
            }
            foreach ($this->config->get('inputLanguageList', []) as $code) {
                $this->cachedLanguages[$code] = $codeToName[$code] ?? $code;
            }
        }

        return $this->cachedLanguages;
    }

    public function getAttributeLabel(array $row, string $languageCode, array $languages): string
    {
        $currentLocale = $this->getCachedCurrentLocale();
        $nameKey       = $this->prepareKey('name', $row);

        if (!empty($currentLocale)) {
            if (!empty($currentLocale->get('displayLabelsInContentLanguage'))) {
                if (!empty($row['name_' . strtolower($languageCode)])) {
                    return $row['name_' . strtolower($languageCode)];
                }
            }

            if (array_key_exists($currentLocale->get('languageCode'), $languages)) {
                if ($languageCode === $currentLocale->get('languageCode')) {
                    return $row[$nameKey];
                }
                if (empty($languageCode)) {
                    foreach ($this->config->get('referenceData.Language', []) as $v) {
                        if ($v['role'] === 'main') {
                            return $row[$nameKey] . ' / ' . $v['name'];
                        }
                    }
                }
            }
        }

        $res = $row[$nameKey];
        if (!empty($languageCode)) {
            $res .= ' / ' . $languages[$languageCode];
        }

        return $res;
    }

    protected function prepareKey(string $nameKey, array $row): string
    {
        $currentLocale = $this->getCachedCurrentLocale();
        if (!empty($currentLocale)) {
            $languageNameKey = $nameKey . '_' . strtolower($currentLocale->get('languageCode'));
            if (!empty($row[$languageNameKey])) {
                $nameKey = $languageNameKey;
            }
        }

        return $nameKey;
    }

    protected function convertSubquery(IEntity $entity, string $foreignEntity, array &$item): void
    {
        if (empty($item['subQuery'])) {
            return;
        }

        $foreignRepository = $this->em->getRepository($foreignEntity);

        $sp = $this->getSelectManagerFactory()
            ->create($foreignEntity)
            ->getSelectParams(['where' => $item['subQuery']], true, true);

        $sp['select'] = ['id'];

        $qb1 = $foreignRepository->getMapper()->createSelectQueryBuilder($foreignRepository->get(), $sp, true);

        $item['value'] = [
            "innerSql" => [
                "sql"        => str_replace(
                    $this->em->getRepository($entity->getEntityName())->getMapper()->getQueryConverter()->getMainTableAlias(),
                    'sbq_' . IdGenerator::unsortableId(), $qb1->getSql()
                ),
                "parameters" => $qb1->getParameters()
            ]
        ];
    }

    protected function extractPrefixWhere(?string $data): array
    {
        if (empty($data)) {
            return [];
        }
        $parsed = json_decode($data, true);
        return $parsed['where'] ?? [];
    }

    protected function convertWhere(IEntity $entity, array $attribute, array $item): array
    {
        return [];
    }

    protected function prepareConditionalProperties(array $row): ?array
    {
        $keyMap = [
            'conditional_required'        => 'required',
            'conditional_visible'         => 'visible',
            'conditional_protected'       => 'protected',
            'conditional_read_only'       => 'readOnly',
            'conditional_disable_options' => 'disableOptions'
        ];

        $conditions = [];
        foreach ($keyMap as $key => $property) {
            if (!empty($row[$key])) {
                $value = @json_decode($row[$key], true);
                if (!empty($value)) {
                    $conditions[$property] = $value;
                }
            }
        }

        if (empty($conditions)) {
            return null;
        }

        return $conditions;
    }

    protected function getSelectManagerFactory(): SelectManagerFactory
    {
        return $this->selectManagerFactory;
    }

    protected function getTableWhereBuilder(): TableWhereBuilder
    {
        return $this->em->getContainer()->get(TableWhereBuilder::class);
    }

    protected function getUser(): User
    {
        return $this->em->getContainer()->get('user');
    }
}
