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

class Matchings extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return 'matchings';
    }

    public function load(): array
    {
        try {
            return $this->dbal->createQueryBuilder()
                ->select('id, number, type, entity, master_entity, is_active')
                ->from('matching')
                ->where('deleted=:false')
                ->andWhere('number IS NOT NULL')
                ->andWhere('type IS NOT NULL')
                ->andWhere('entity IS NOT NULL')
                ->andWhere('master_entity IS NOT NULL')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        } catch (\Throwable) {
            return [];
        }
    }
}
