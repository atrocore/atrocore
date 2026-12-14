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

namespace Atro\DTOs;

final readonly class ActionResultDTO
{
    public function __construct(
        public bool $executed,
        public ?bool $inBackground,
        public bool $success,
        public ?string $message = null
    ) {
    }

    public static function done(bool $success = true, ?string $message = null): self
    {
        return new self(true, false, $success, $message);
    }

    public static function queued(?string $message = null): self
    {
        return new self(true, true, true, $message);
    }

    public static function skipped(?string $message = null): self
    {
        return new self(false, false, false, $message);
    }

    public static function failed(?string $message = null, bool $executed = true): self
    {
        return new self($executed, false, false, $message);
    }

    public static function fromLegacy(bool $result): self
    {
        return new self($result, null, $result);
    }

    public function toBool(): bool
    {
        return $this->executed && $this->success;
    }

    public function toArray(): array
    {
        return [
            'executed'     => $this->executed,
            'inBackground' => $this->inBackground,
            'success'      => $this->success,
            'message'      => $this->message,
        ];
    }
}
