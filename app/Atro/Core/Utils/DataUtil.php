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

namespace Atro\Core\Utils;

class DataUtil
{
    /**
     * Array item which means "append items to the existing list" instead of replacing it.
     */
    public const APPEND_MARKER = '__APPEND__';

    /**
     * Deep merges $overrideData into $data:
     * - associative arrays are merged key by key, an empty array leaves an associative array as is;
     * - lists are replaced, unless the override list contains APPEND_MARKER, then its items are appended;
     * - scalars are replaced.
     */
    public static function merge(mixed $data, mixed $overrideData): mixed
    {
        if (is_array($overrideData)) {
            if ($overrideData === []) {
                return is_array($data) && !array_is_list($data) ? $data : [];
            }

            return array_is_list($overrideData)
                ? self::mergeList($data, $overrideData)
                : self::mergeMap($data, $overrideData);
        }

        if ($data === [] && empty($overrideData)) {
            return [];
        }

        return $overrideData;
    }

    private static function mergeMap(mixed $data, array $overrideData): array
    {
        if (!is_array($data) || array_is_list($data)) {
            $data = [];
        }

        foreach ($overrideData as $key => $value) {
            $data[$key] = isset($data[$key]) ? self::merge($data[$key], $value) : self::removeAppendMarker($value);
        }

        return $data;
    }

    private static function mergeList(mixed $data, array $overrideData): array
    {
        if (!in_array(self::APPEND_MARKER, $overrideData, true)) {
            return $overrideData;
        }

        if (!is_array($data)) {
            $data = [];
        }

        foreach ($overrideData as $item) {
            if ($item !== self::APPEND_MARKER) {
                $data[] = $item;
            }
        }

        return $data;
    }

    private static function removeAppendMarker(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        $isList = array_is_list($data);
        $isRemoved = false;
        foreach ($data as $key => $value) {
            if ($value === self::APPEND_MARKER) {
                unset($data[$key]);
                $isRemoved = true;
            } else {
                $data[$key] = self::removeAppendMarker($value);
            }
        }

        return $isRemoved && $isList ? array_values($data) : $data;
    }
}
