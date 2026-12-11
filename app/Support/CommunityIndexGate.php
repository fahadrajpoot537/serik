<?php

namespace App\Support;

use App\Jobs\RebuildCommunityIndexJob;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cache for /api/v1/community-index.
 *
 * A web request never runs the group-by. On Windows, max_execution_time is
 * wall-clock time and does not interrupt a blocking MySQL call, so the 15s
 * PHP limit was logged only after MySQL's 20s statement cap returned, and the
 * client saw HTTP 500 at about 20s with no [community-index] line.
 *
 * The request serves the last good copy. RebuildCommunityIndexJob builds on
 * the high worker, which is already running, with its own longer limit.
 *
 * Rollback: SERIK_COMMUNITY_INDEX_GUARD=false
 */
final class CommunityIndexGate
{
    public const FRESH_KEY = 'serik_community_index_public_v2';

    public const STALE_KEY = 'serik_community_index_public_stale_v1';

    public const FAIL_KEY = 'serik_community_index_public_fail_v1';

    public const LOCK_KEY = 'serik:community-index:build';

    public const QUEUED_KEY = 'serik:community-index:queued';

    public static function enabled(): bool
    {
        return (bool) config('serik.community_index.guard', true);
    }

    public static function hasFreshCopy(): bool
    {
        return self::fresh() !== null;
    }

    /**
     * Last good copy only. Never runs the group-by.
     *
     * @return array{rows: array<int, mixed>, source: string}
     */
    public static function resolve(): array
    {
        $fresh = self::fresh();
        if ($fresh !== null) {
            return self::result(self::present($fresh), 'HIT');
        }

        if (! self::coolingDown()) {
            self::queueRebuild();
        }

        $rows = self::present(self::stale());
        if ($rows === []) {
            return self::result([], 'EMPTY');
        }

        return self::result($rows, self::coolingDown() ? 'COOLDOWN' : 'STALE');
    }

    /**
     * Called by RebuildCommunityIndexJob. The web request does not call this.
     *
     * @param  (callable(): mixed)|null  $builder
     * @return array<int, mixed>
     */
    public static function rebuild(?callable $builder = null): array
    {
        @set_time_limit(0);
        $timeoutMs = max(20000, (int) config('serik.community_index.job_timeout_ms', 90000));

        try {
            if (self::requiresTimeout() && ! self::applyStatementTimeout($timeoutMs)) {
                Log::error('[community-index] statement timeout unavailable', [
                    'timeout_ms' => $timeoutMs,
                ]);
            }

            $builder ??= static function () {
                if (app()->bound('serik.community-index.builder')) {
                    return app('serik.community-index.builder')();
                }

                return app(\Botble\RealEstate\Services\PropertySearchService::class)->buildPublicCommunityIndex();
            };
            $built = $builder();
            if (! is_array($built)) {
                $built = [];
            }

            $built = self::present($built);
            self::store($built);

            return $built;
        } catch (Throwable $e) {
            self::markCooldown();
            Log::error('[community-index] build failed', [
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return self::present(self::stale());
        } finally {
            self::clearStatementTimeout();
            self::releaseRebuildLock();
        }
    }

    /**
     * Drop the single-flight markers. A failed or finished build must accept
     * another job. A hard kill cannot run this; uniqueFor expires the lock
     * inside the worker timeout instead of leaving it held.
     */
    public static function releaseRebuildLock(): void
    {
        try {
            (new UniqueLock(Cache::store()))->release(new RebuildCommunityIndexJob());
        } catch (Throwable) {
        }

        try {
            Cache::forget(self::QUEUED_KEY);
        } catch (Throwable) {
        }
    }

    public static function queueRebuild(): void
    {
        if (config('queue.default') === 'sync') {
            Log::warning('[community-index] rebuild skipped because QUEUE_CONNECTION is sync');

            return;
        }

        $ttl = max(60, (int) config('serik.community_index.job_timeout', 180));
        try {
            if (! Cache::add(self::QUEUED_KEY, 1, $ttl)) {
                return;
            }
        } catch (Throwable $e) {
            Log::error('[community-index] rebuild was not queued', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return;
        }

        RebuildCommunityIndexJob::dispatch();
    }

    public static function usableName(?string $name): bool
    {
        $name = trim((string) $name);
        if ($name === '' || strcasecmp($name, 'null') === 0 || strcasecmp($name, 'undefined') === 0) {
            return false;
        }

        return ! preg_match('/^[A-Z]\d+$/i', $name);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<int, mixed>
     */
    public static function present(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = (string) ($row['n'] ?? $row['name'] ?? '');
            if (! self::usableName($name)) {
                continue;
            }

            $out[] = $row;
        }

        return $out;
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
