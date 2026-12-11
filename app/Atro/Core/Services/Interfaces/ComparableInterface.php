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

namespace Atro\Core\Services\Interfaces;

/**
 * The records of the entity can be compared with each other. Implemented by Atro\Core\Services\Traits\ComparableTrait.
 */
interface ComparableInterface
{
    /**
     * @param array $records [['entityName' => string, 'id' => string, 'versionId' => ?string], ...]
     */
    public function getCompareData(array $records, array $links = []): array;

    /**
     * @param array $items the records of this entity by key: [key => ['entityName' => string, 'id' => string, 'versionId' => ?string], ...]
     *
     * @return array the data of each of the records, by the keys of the items
     */
    public function getCompareRecords(array $items, array $links = [], ?\ArrayObject $cache = null): array;
}
