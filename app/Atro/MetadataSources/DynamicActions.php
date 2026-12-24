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

class DynamicActions extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return 'dynamic_action';
    }

    public function load(): array
    {
        try {
            return $this->dbal->createQueryBuilder()
                ->select('a.*, COALESCE(tc.target_entity, tu.target_entity, tcu.target_entity, td.target_entity) AS target_entity, te.show_email_preview, te.email_template_id, tcs.handler')
                ->from($this->dbal->quoteIdentifier('action'), 'a')
                ->leftJoin('a', 'action_type_create', 'tc', 'tc.id = a.id')
                ->leftJoin('a', 'action_type_update', 'tu', 'tu.id = a.id')
                ->leftJoin('a', 'action_type_create_or_update', 'tcu', 'tcu.id = a.id')
                ->leftJoin('a', 'action_type_delete', 'td', 'td.id = a.id')
                ->leftJoin('a', 'action_type_email', 'te', 'te.id = a.id')
                ->leftJoin('a', 'action_type_custom', 'tcs', 'tcs.id = a.id')
                ->where('a.deleted = :false')
                ->andWhere('a.is_active = :true')
                ->setParameter('true', true, ParameterType::BOOLEAN)
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
