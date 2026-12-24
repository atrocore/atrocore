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
use Atro\Repositories\PreviewTemplate;
use Doctrine\DBAL\ParameterType;

class PreviewTemplates extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return PreviewTemplate::CACHE_NAME;
    }

    public function load(): array
    {
        try {
            return $this->dbal->createQueryBuilder()
                ->select('id, name, entity_type, data')
                ->from('preview_template')
                ->where('is_active = :true')
                ->andWhere('deleted = :false')
                ->setParameter('true', true, ParameterType::BOOLEAN)
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
