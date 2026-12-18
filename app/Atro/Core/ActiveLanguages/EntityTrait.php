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

trait EntityTrait
{
    private ?string $activeLanguagesKey = null;

    public function getValueMap(): object
    {
        $result = parent::getValueMap();

        $resolver = $this->getActiveLanguagesResolver();
        if (!$resolver->isEnabled($this->getEntityName())) {
            return $result;
        }

        $activeLanguages = $this->get('activeLanguages');
        foreach ($this->entityDefs['fields'] as $fieldName => $defs) {
            if (!empty($defs['multilangLocale']) && !in_array($defs['multilangLocale'], $activeLanguages, true)) {
                unset($result->$fieldName);
            }
        }

        return $result;
    }

    public function _getActiveLanguages(): array
    {
        $resolver = $this->getActiveLanguagesResolver();
        if (!$resolver->isEnabled($this->getEntityName())) {
            return [];
        }

        $key = $this->get('id') . '|' . implode(',', $resolver->getLoadedRelatedIds($this) ?? ['-']);
        if ($this->activeLanguagesKey !== $key || !array_key_exists('activeLanguages', $this->valuesContainer)) {
            $this->activeLanguagesKey = $key;
            $this->valuesContainer['activeLanguages'] = $resolver->resolve($this);
        }

        return $this->valuesContainer['activeLanguages'];
    }

    private function getActiveLanguagesResolver(): Resolver
    {
        return $this->getEntityManager()->getContainer()->get(Resolver::class);
    }
}
