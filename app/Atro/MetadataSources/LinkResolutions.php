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

class LinkResolutions extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return 'link_resolution';
    }

    public function load(): array
    {
        try {
            return $this->dbal->createQueryBuilder()
                ->select('id, contributor_entity_id, original_link_entity_id, source_link_field, resolved_link_field')
                ->from('link_resolution')
                ->where('deleted = :false')
                ->andWhere('contributor_entity_id IS NOT NULL')
                ->andWhere('original_link_entity_id IS NOT NULL')
                ->andWhere('resolved_link_field IS NOT NULL')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
