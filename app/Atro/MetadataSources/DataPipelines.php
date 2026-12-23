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

class DataPipelines extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return 'data_pipeline';
    }

    public function load(): array
    {
        try {
            return $this->dbal->createQueryBuilder()
                ->select('id, source_entity_id, target_entity_id')
                ->from('data_pipeline')
                ->where('deleted = :false')
                ->andWhere('source_entity_id IS NOT NULL')
                ->andWhere('target_entity_id IS NOT NULL')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
