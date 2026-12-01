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

namespace Atro\SelectManagers;

use Atro\Core\ActionManager;
use Atro\Core\SelectManagers\Base;

class Action extends Base
{
    protected function boolFilterNotActionSet(array &$result): void
    {
        $result['whereClause'][] = [
            'type!=' => 'set'
        ];
    }

    protected function boolFilterExecutableViaScheduledJob(array &$result): void
    {
        $this->excludeTypesDisabledFor(ActionManager::TRIGGER_SCHEDULED_JOB, $result);
    }

    protected function boolFilterExecutableViaWorkflow(array &$result): void
    {
        $this->excludeTypesDisabledFor(ActionManager::TRIGGER_WORKFLOW, $result);
    }

    protected function boolFilterExecutableViaIncomingWebhook(array &$result): void
    {
        $this->excludeTypesDisabledFor(ActionManager::TRIGGER_INCOMING_WEBHOOK, $result);
    }

    protected function boolFilterExecutableViaActionSet(array &$result): void
    {
        $this->excludeTypesDisabledFor(ActionManager::TRIGGER_ACTION_SET, $result);
    }

    protected function excludeTypesDisabledFor(string $trigger, array &$result): void
    {
        $flag = ActionManager::TRIGGER_DISABLING_FLAGS[$trigger];

        $types = [];
        foreach ($this->getMetadata()->get(['action', 'typesData']) ?? [] as $type => $data) {
            if (!empty($data[$flag])) {
                $types[] = $type;
            }
        }

        if (!empty($types)) {
            $result['whereClause'][] = [
                'type!=' => $types
            ];
        }
    }
}
