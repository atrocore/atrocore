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

namespace Atro\Core\Http;

class RequestHeaders
{
    public static function get(string $name): ?string
    {
        try {
            $headers = \getallheaders();
        } catch (\Throwable $e) {
            $headers = [];
        }

        foreach ($headers as $k => $v) {
            if (strtolower($name) === strtolower($k)) {
                return $v;
            }
        }

        return null;
    }

    public static function isMetaRequested(): bool
    {
        $groups = self::getRequestedMetaGroups();
        if ($groups !== null) {
            return !empty($groups);
        }

        $meta = self::get('With-Meta');
        if (empty($meta)) {
            return false;
        }

        return $meta == 1 || $meta == '1' || strtolower(trim($meta)) == 'true';
    }

    public static function isMetaGroupRequested(string $group): bool
    {
        if (!self::isMetaRequested()) {
            return false;
        }

        $groups = self::getRequestedMetaGroups();

        return $groups === null || in_array($group, $groups, true);
    }

    /** @return string[]|null */
    public static function getRequestedMetaGroups(): ?array
    {
        $header = self::get('With-Meta-Groups');
        if ($header === null) {
            return null;
        }

        $groups = [];
        foreach (explode(',', $header) as $group) {
            $group = trim($group);
            if ($group !== '') {
                $groups[] = $group;
            }
        }

        return $groups;
    }

    /** @return string[] */
    public static function getRequestedLinkedFields(): array
    {
        $names = [];
        foreach (explode(',', (string)self::get('Meta-Linked-Fields')) as $name) {
            $name = trim($name);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    public static function getLanguagePrism(): ?string
    {
        $language = self::get('language');
        if (!empty($GLOBALS['languagePrism'])) {
            $language = $GLOBALS['languagePrism'];
        }

        return $language;
    }
}
