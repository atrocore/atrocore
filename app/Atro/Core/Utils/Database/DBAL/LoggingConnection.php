<?php

namespace Atro\Core\Utils\Database\DBAL;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

class LoggingConnection extends \Doctrine\DBAL\Connection
{
    private const MANY_JOINS_THRESHOLD = 8;

    public function executeQuery(string $sql, array $params = [], $types = [], ?\Doctrine\DBAL\Cache\QueryCacheProfile $qcp = null): \Doctrine\DBAL\Result
    {
        $manyJoins = $this->hasManyJoins($sql);

        if ($manyJoins) {
            parent::executeStatement('SET join_collapse_limit = 1');
        }

        try {
            if (isset($GLOBALS['debugSQL'])) {
                $start = microtime(true);
                $result = parent::executeQuery($sql, $params, $types);
                $executionTime = number_format((microtime(true) - $start) * 1000, 2);

                $GLOBALS['debugSQL'][] = "[{$executionTime}ms] " . $sql .
                    (!empty($params) ? " | Parameters: " . json_encode($params) : "");

                return $result;
            }

            return parent::executeQuery($sql, $params, $types);
        } finally {
            if ($manyJoins) {
                $this->resetJoinCollapseLimit();
            }
        }
    }

    public function executeStatement($sql, array $params = [], array $types = []): int
    {
        if (isset($GLOBALS['debugSQL'])) {
            $start = microtime(true);
            try {
                $result = parent::executeStatement($sql, $params, $types);
            } catch (\Throwable $e) {
                throw $e;
            }
            $executionTime = number_format((microtime(true) - $start) * 1000, 2);

            $GLOBALS['debugSQL'][] = "[{$executionTime}ms] " . $sql .
                (!empty($params) ? " | Parameters: " . json_encode($params) : "");

            return $result;
        }

        return parent::executeStatement($sql, $params, $types);
    }

    private function hasManyJoins(string $sql): bool
    {
        if (!$this->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return false;
        }

        return substr_count($sql, ' JOIN ') >= self::MANY_JOINS_THRESHOLD;
    }

    private function resetJoinCollapseLimit(): void
    {
        try {
            parent::executeStatement('RESET join_collapse_limit');
        } catch (\Throwable $e) {
        }
    }
}
