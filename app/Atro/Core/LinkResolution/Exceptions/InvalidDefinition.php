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

namespace Atro\Core\LinkResolution\Exceptions;

class InvalidDefinition extends \Exception
{
    public function __construct(private readonly string $key, private readonly array $arguments = [])
    {
        parent::__construct($key);
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getArguments(): array
    {
        return $this->arguments;
    }
}
