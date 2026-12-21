<?php
/*
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

namespace Atro\TwigFunction;

use Atro\Core\Twig\AbstractTwigFunction;
use Atro\Core\Utils\Language;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;

class FormatField extends AbstractTwigFunction
{

    public function __construct(private readonly Language $language, private readonly EntityManager $entityManager)
    {
    }

    public function run(Entity $entity, string $field): string|null
    {
        if ($field == 'id') {
            return $entity->id;
        }

        if (empty($metadata = $entity->entityDefs['fields'][$field] ?? null)) {
            return null;
        }

        $value = $entity->get($field);

        if (in_array($metadata['type'], ['rangeInt', 'rangeFloat'])) {
            $value = ($entity->get($field . 'From') ?? 'Null') . ' – ' . ($entity->get($field . 'To') ?? 'Null');
        } else if ($metadata['type'] == 'enum') {
            $value = $this->language->translateOption($value, $field, $entity->getEntityType());
        } else if ($metadata['type'] == 'multiEnum' && is_array($value)) {
            $value = array_map(fn($i) => $this->language->translateOption($i, $field, $entity->getEntityType()), $value);
        } else if ($metadata['type'] == 'bool' && is_bool($value)) {
            $value = $value ? 'True' : 'False';
        } else if (in_array($metadata['type'], ['link', 'linkMultiple'])) {
            list($attributeValue, $attributeValueName) = match ($metadata['type']) {
                'link'        => [$entity->get($field . 'Id'), $entity->get($field . 'Name')],
                'linkMultiple' => [$entity->get($field . 'Ids'), $entity->get($field . 'Names')]
            };

            if (is_array($attributeValue)) {
                $names = (array)$attributeValueName;
                $missingIds = array_values(array_filter($attributeValue, fn($v) => empty($names[$v])));
                if (!empty($missingIds)) {
                    $names = array_replace($names, $this->loadNames($metadata, $missingIds));
                }
                $value = array_map(fn($v) => $names[$v] ?? $v, $attributeValue);
            } else {
                if (empty($attributeValueName) && !empty($attributeValue)) {
                    $attributeValueName = $this->loadNames($metadata, [$attributeValue])[$attributeValue] ?? null;
                }
                $value = $attributeValueName ?: $attributeValue;
            }
        } else if ($metadata['type'] == 'markdown') {
            $value = (new \Parsedown())->parse($value);
        }

        if ($value && $entity->get($field . 'UnitName')) {
            $value .= ' ' . $entity->get($field . 'UnitName');
        } else if ($value && $entity->get($field . 'Unit')) {
            $value .= ' ' . $entity->get($field . 'Unit');
        }

        if ($value instanceof EntityCollection) {
            $value = iterator_to_array($value);
        }

        if (is_array($value)) {
            $value = implode(', ', array_map(fn($i) => (string)$i, $value)) ?: null;
        }

        return $value;
    }

    private function loadNames(array $metadata, array $ids): array
    {
        if (empty($metadata['entity']) || empty($ids)) {
            return [];
        }

        $foreignName = $metadata['foreignName'] ?? 'name';

        $names = [];
        foreach ($this->entityManager->getRepository($metadata['entity'])->where(['id' => $ids])->find() as $item) {
            $names[$item->get('id')] = $item->get($foreignName);
        }

        return $names;
    }
}
