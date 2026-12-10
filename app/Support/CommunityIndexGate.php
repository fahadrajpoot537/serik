<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Single-flight cache for /api/v1/community-index.
 *
 * The cold query is a JSON_EXTRACT group-by. PHP's set_time_limit does not
 * interrupt a blocking MySQL call, and SerikCache::remember gives up its lock
 * after 15s then lets every waiter run the query. IIS then kills those workers
 * around 120s and returns HTTP 500.
 *
 * One request builds. Others wait briefly and receive the previous payload, or
 * an empty list, without starting another scan. The build is allowed only when
 * the database accepted a statement timeout.
 *
 * Rollback: SERIK_COMMUNITY_INDEX_GUARD=false
 */
final class CommunityIndexGate
{
    public const FRESH_KEY = 'serik_community_index_public_v2';

    public const STALE_KEY = 'serik_community_index_public_stale_v1';

    public const FAIL_KEY = 'serik_community_index_public_fail_v1';

    public const LOCK_KEY = 'serik:community-index:build';

    public static function enabled(): bool
    {
        return (bool) config('serik.community_index.guard', true);
    }

    /**
     * @param  callable(): mixed  $builder
     * @return array{rows: array<int, mixed>, source: string}
     */
    public static function resolve(callable $builder): array
    {
        $fresh = self::fresh();
        if ($fresh !== null) {
            return self::result($fresh, 'HIT');
        }

        if (self::coolingDown()) {
            return self::result(self::stale(), 'COOLDOWN');
        }

        $timeoutMs = max(500, (int) config('serik.community_index.timeout_ms', 4000));
        $lockSeconds = max(
            (int) config('serik.community_index.lock_seconds', 12),
            (int) ceil($timeoutMs / 1000) + 4
        );
        $waitSeconds = max(0, (int) config('serik.community_index.wait_seconds', 2));
        $source = 'MISS';

        try {
            $rows = Cache::lock(self::LOCK_KEY, $lockSeconds)->block(
                $waitSeconds,
                function () use ($builder, $timeoutMs, &$source) {
                    $again = self::fresh();
                    if ($again !== null) {
                        $source = 'HIT';

                        return $again;
                    }

                    if (self::coolingDown()) {
                        $source = 'COOLDOWN';

                        return self::stale();
                    }

                    if (self::requiresTimeout() && ! self::applyStatementTimeout($timeoutMs)) {
                        self::clearStatementTimeout();
                        self::markCooldown();
                        SerikSafeLog::write('warning', '[community-index] statement timeout unavailable; skipped cold build');
                        $source = 'SKIPPED';

                        return self::stale();
                    }

                    try {
                        @set_time_limit(min(15, max(5, (int) ceil($timeoutMs / 1000) + 2)));
                        $built = $builder();
                    } catch (Throwable $e) {
                        self::markCooldown();
                        SerikSafeLog::write('warning', '[community-index] build failed', [
                            'error' => mb_substr($e->getMessage(), 0, 300),
                        ]);
                        $source = 'ERROR';

                        return self::stale();
                    } finally {
                        self::clearStatementTimeout();
                    }

                    if (! is_array($built)) {
                        $built = [];
                    }

                    self::store($built);
                    $source = 'MISS';

                    return $built;
                }
            );
        } catch (LockTimeoutException) {
            return self::result(self::stale(), 'BUSY');
        } catch (Throwable $e) {
            SerikSafeLog::write('warning', '[community-index] lock failed; skipped cold build', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return self::result(self::stale(), 'BUSY');
        }

        return self::result(is_array($rows) ? $rows : [], $source);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array{rows: array<int, mixed>, source: string}
     */
    private static function result(array $rows, string $source): array
    {
        return [
            'rows' => $rows,
            'source' => $source,
        ];
    }

    /**
     * @return array<int, mixed>|null
     */
    private static function fresh(): ?array
    {
        $value = SerikCache::get(self::FRESH_KEY);

        return is_array($value) ? $value : null;
    }

    /**
     * @return array<int, mixed>
     */
    private static function stale(): array
    {
        $value = SerikCache::get(self::STALE_KEY);

        return is_array($value) ? $value : [];
    }

    private static function coolingDown(): bool
    {
        return SerikCache::get(self::FAIL_KEY) === 1;
    }

    private static function markCooldown(): void
    {
        $ttl = max(5, (int) config('serik.community_index.failure_ttl', 30));
        SerikCache::put(self::FAIL_KEY, 1, $ttl);
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    private static function store(array $rows): void
    {
        $ttl = max(60, (int) config('serik.community_index.ttl', 21600));
        SerikCache::put(self::FRESH_KEY, $rows, $ttl);
        SerikCache::forget(self::FAIL_KEY);

        if ($rows === []) {
            return;
        }

        $staleTtl = max($ttl, (int) config('serik.community_index.stale_ttl', 604800));
        SerikCache::put(self::STALE_KEY, $rows, $staleTtl);
    }

    private static function requiresTimeout(): bool
    {
        return (bool) config('serik.community_index.require_statement_timeout', true);
    }

    /**
     * MySQL uses MAX_EXECUTION_TIME in milliseconds. MariaDB uses max_statement_time in seconds.
     * Either one is enough. Both are cleared by clearStatementTimeout().
     */
    private static function applyStatementTimeout(int $ms): bool
    {
        $ms = max(100, $ms);
        $seconds = max(1, (int) ceil($ms / 1000));

        $mysql = self::trySessionTimeout(
            'SET SESSION MAX_EXECUTION_TIME = '.$ms,
            'max_execution_time',
            (float) $ms
        );
        $maria = self::trySessionTimeout(
            'SET SESSION max_statement_time = '.$seconds,
            'max_statement_time',
            (float) $seconds
        );

        return $mysql || $maria;
    }

    private static function trySessionTimeout(string $sql, string $variable, float $expected): bool
    {
        try {
            DB::statement($sql);
        } catch (Throwable) {
            return false;
        }

        try {
            $row = DB::selectOne('SHOW VARIABLES WHERE Variable_name = ?', [$variable]);
        } catch (Throwable) {
            return false;
        }

        $actual = self::variableValue($row);

        return $actual !== null && abs($actual - $expected) <= 0.05;
    }

    private static function variableValue(mixed $row): ?float
    {
        if (is_object($row)) {
            $row = (array) $row;
        }

        if (! is_array($row)) {
            return null;
        }

        foreach (['Value', 'value', 'VARIABLE_VALUE'] as $key) {
            if (array_key_exists($key, $row) && is_numeric($row[$key])) {
                return (float) $row[$key];
            }
        }

        return null;
    }

    private static function clearStatementTimeout(): void
    {
        foreach ([
            'SET SESSION MAX_EXECUTION_TIME = 0',
            'SET SESSION max_statement_time = 0',
        ] as $sql) {
            try {
                DB::statement($sql);
            } catch (Throwable) {
            }
        }
    }
}
