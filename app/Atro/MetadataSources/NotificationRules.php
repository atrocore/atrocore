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
use Atro\Repositories\NotificationRule;
use Doctrine\DBAL\ParameterType;

class NotificationRules extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return NotificationRule::CACHE_NAME;
    }

    public function load(): array
    {
        try {
            $notificationRules = $this->dbal->createQueryBuilder()
                ->select('nr.*')
                ->from($this->dbal->quoteIdentifier('notification_rule'), 'nr')
                ->leftJoin('nr', 'notification_profile', 'np', 'nr.notification_profile_id = np.id AND np.deleted = :false')
                ->where('nr.is_active = :true')
                ->andWhere('nr.deleted = :false')
                ->andWhere('np.is_active = :true')
                ->setParameter('true', true, ParameterType::BOOLEAN)
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchAllAssociative();
        } catch (\Throwable $e) {
            $notificationRules = [];
        }

        $users = [];
        $notificationProfilesIds = [];

        foreach ($notificationRules as $notificationRule) {
            $notificationProfileId = $notificationRule['notification_profile_id'];
            if (isset($users[$notificationProfileId])) {
                continue;
            }

            try {
                $users[$notificationProfileId] = NotificationRule::getNotificationProfileUsers($notificationProfileId, $this->config, $this->dbal);
                if (!empty($users[$notificationProfileId])) {
                    $notificationProfilesIds[] = $notificationProfileId;
                }
            } catch (\Throwable $e) {
                $users[$notificationProfileId] = [];
            }
        }

        return [
            'notificationProfilesIds' => $notificationProfilesIds,
            'notificationRules'       => $notificationRules,
            'users'                   => $users,
        ];
    }
}
