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

namespace Atro\Core\ExpressionLanguage\Compiled;

use Espo\ORM\Entity;

final readonly class ActionConditionContext
{
    public function __construct(
        public Entity $entity,
        public Entity $user,
        public ?array $uiRecord = null,
        public ?string $uiRecordFromName = null,
        public ?array $uiRecordFrom = null
    ) {
    }
}
