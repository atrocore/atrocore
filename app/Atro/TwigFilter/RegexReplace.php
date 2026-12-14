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

namespace Atro\TwigFilter;

use Atro\Core\Exceptions\Error;
use Atro\Core\Twig\AbstractTwigFilter;

class RegexReplace extends AbstractTwigFilter
{
    public function filter($value, string $pattern = '', string $replacement = '')
    {
        if (!is_string($value)) {
            return $value;
        }

        $result = @preg_replace($pattern, $replacement, $value);
        if ($result === null) {
            $message = preg_last_error() === PREG_INTERNAL_ERROR ? (error_get_last()['message'] ?? '') : preg_last_error_msg();
            throw new Error(sprintf("regex_replace: invalid pattern '%s': %s", $pattern, $message));
        }

        return $result;
    }
}
