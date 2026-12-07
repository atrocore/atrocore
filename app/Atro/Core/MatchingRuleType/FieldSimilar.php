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

use Espo\ORM\Entity;

class FieldSimilar extends AbstractMatchingRule
{
    public static function getSupportedFieldTypes(): array
    {
        return [
            "markdown",
            "text",
            "url",
            "varchar",
            "wysiwyg",
            "array",
            "multiEnum"
        ];
    }

    public function match(Entity $stageEntity, array $masterEntityData): float
    {
        if (!empty($this->settings->get('attributeId'))) {
            $attributeId = $this->settings->get('attributeId');
            $entityName  = $stageEntity->getEntityName();
            $stageValue  = $this->loadAttributeRawValue($entityName, $stageEntity->id, $attributeId, $this->settings->get('field'));
            $masterValue = $this->loadAttributeRawValue($this->rule->getMatching()?->get('masterEntity') ?? $entityName, $masterEntityData['id'], $attributeId, $this->settings->get('field'));

            if ($stageValue === false || $masterValue === false) {
                return 0.0;
            }

            $attribute = $this->getEntityManager()->getEntity('Attribute', $attributeId);
            if ($attribute && in_array($attribute->get('type'), ['array', 'multiEnum', 'linkMultiple'])) {
                $stageValue  = is_string($stageValue) ? (json_decode($stageValue, true) ?? []) : ($stageValue ?? []);
                $masterValue = is_string($masterValue) ? (json_decode($masterValue, true) ?? []) : ($masterValue ?? []);
                if (empty($stageValue) || empty($masterValue)) {
                    return 0.0;
                }
                sort($stageValue);
                sort($masterValue);

                return $stageValue === $masterValue ? $this->getWeight() : 0.0;
            }

            $stageValue  = str_replace(' ', '', mb_strtolower(trim((string)$stageValue)));
            $masterValue = str_replace(' ', '', mb_strtolower(trim((string)$masterValue)));

            if ($stageValue === '' || $masterValue === '') {
                return 0.0;
            }

            return $stageValue === $masterValue ? $this->getWeight() : 0.0;
        }

        $field = $this->settings->get('field');
        $fieldType = $this->getMetadata()->get("entityDefs.{$stageEntity->getEntityName()}.fields.{$field}.type");

        if (in_array($fieldType, ['array', 'linkMultiple', 'multiEnum'])) {
            $stageValue = $fieldType === 'linkMultiple'
                ? ($stageEntity->get($field . 'Ids') ?? [])
                : ($stageEntity->get($field) ?? []);
            $masterValue = $this->getMasterValue($masterEntityData, $field . 'Ids') ?? $this->getMasterValue($masterEntityData, $field) ?? [];

            if (is_string($masterValue)) {
                $masterValue = json_decode($masterValue, true) ?? [];
            }

            if (!is_array($stageValue) || !is_array($masterValue) || empty($stageValue) || empty($masterValue)) {
                return 0.0;
            }

            sort($stageValue);
            sort($masterValue);

            return $stageValue === $masterValue ? $this->getWeight() : 0.0;
        }

        $stageValue = str_replace(' ', '', mb_strtolower(trim((string)$stageEntity->get($field))));
        $masterValue = str_replace(' ', '', mb_strtolower(trim((string)($this->getMasterValue($masterEntityData, $field) ?? ''))));

        if ($stageValue === '' || $masterValue === '') {
            return 0.0;
        }

        return $stageValue === $masterValue ? $this->getWeight() : 0.0;
    }
}
