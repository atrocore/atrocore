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

namespace Atro\Core\LinkResolution;

use Atro\Core\Utils\Util;

class PipelineGraph
{
    private const MAX_DEPTH = 8;

    public function __construct(private readonly array $scopes)
    {
    }

    public static function getTargetField(string $entityName): string
    {
        return 'target' . ucfirst(Util::toCamelCase($entityName));
    }

    public function findPaths(string $from, string $to): array
    {
        $paths = [];
        $this->walk($from, $to, [$from], $paths);

        return $paths;
    }

    public function getUpstreamEntities(string $to): array
    {
        $result = [];
        foreach ($this->scopes as $scope => $scopeDefs) {
            if ($scope !== $to && !empty($scopeDefs['dataPipelineTargets']) && count($this->findPaths($scope, $to)) > 0) {
                $result[] = $scope;
            }
        }

        return $result;
    }

    public function hasIncomingPipeline(string $entityName): bool
    {
        foreach ($this->scopes as $scopeDefs) {
            if (in_array($entityName, $scopeDefs['dataPipelineTargets'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    public function getContributorEntity(string $masterEntity): ?string
    {
        foreach ($this->scopes as $scope => $scopeDefs) {
            if (($scopeDefs['primaryEntityId'] ?? null) === $masterEntity && ($scopeDefs['role'] ?? null) === 'contributor') {
                return $scope;
            }
        }

        return null;
    }

    private function walk(string $current, string $to, array $path, array &$paths): void
    {
        if ($current === $to) {
            $paths[] = $path;

            return;
        }

        if (count($path) > self::MAX_DEPTH) {
            return;
        }

        foreach ($this->scopes[$current]['dataPipelineTargets'] ?? [] as $next) {
            if (in_array($next, $path, true)) {
                continue;
            }

            $this->walk($next, $to, array_merge($path, [$next]), $paths);
        }
    }
}
