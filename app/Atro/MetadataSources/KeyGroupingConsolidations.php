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

namespace Atro\MetadataSources;

use Atro\Core\Metadata\Sources\AbstractCachedMetadataSource;
use Doctrine\DBAL\ParameterType;

class KeyGroupingConsolidations extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return 'key_grouping_consolidations';
    }

    public function load(): array
    {
        try {
            return $this->dbal->createQueryBuilder()
                ->select('entity_id')
                ->from('consolidation')
                ->where('deleted = :false')
                ->andWhere('grouping = :grouping')
                ->andWhere('entity_id IS NOT NULL')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->setParameter('grouping', 'byKey')
                ->fetchFirstColumn();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
