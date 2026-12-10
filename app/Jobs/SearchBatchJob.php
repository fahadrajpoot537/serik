<?php

namespace App\Jobs;

use App\Support\PropertySearchSync;
use App\Support\SearchBatchYield;
use App\Support\SerikQueue;
use App\Support\SerikQueueMetrics;
use App\Support\SerikSafeLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Global Meilisearch batch drainer. One worker processes a bounded slice of
 * pending property IDs in chunks within a single execution (under the worker
 * lock), then schedules a continuation when work remains.
 */
class SearchBatchJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 45, 120];

    public int $timeout = 300;

    public int $uniqueFor = 3600;

    public function __construct()
    {
        $this->onQueue(SerikQueue::search());
    }

    public function uniqueId(): string
    {
        return 'serik-search-batch-global';
    }

    public function handle(PropertySearchSync $sync): void
    {
        if ($sync->isMeilisearchCircuitOpen()) {
            $delay = max(5, $sync->meilisearchRetryAfterSeconds());
            SerikSafeLog::write('warning', '[SearchBatchJob] Meilisearch cooldown active; retaining pending checkpoint', [
                'pending_count' => $sync->pendingCount(),
                'retry_after_seconds' => $delay,
            ]);
            SerikQueueMetrics::recordRetry(SerikQueue::search());
            $this->release($delay);

            return;
        }

        SerikSafeLog::write('info', '[SearchBatchJob] handle start', [
            'pending_count' => $sync->pendingCount(),
        ]);

        $lock = Cache::lock(PropertySearchSync::WORKER_LOCK_KEY, 600);
        $workerLockAcquired = $lock->get();

        SerikSafeLog::write('info', '[SearchBatchJob] worker lock', [
            'acquired' => $workerLockAcquired,
        ]);

        if (! $workerLockAcquired) {
            SerikSafeLog::write('debug', '[SearchBatchJob] worker lock held — releasing job for retry');
            SerikQueueMetrics::recordRetry(SerikQueue::search());
            $this->release(5);

            return;
        }

        $batches = 0;
        $otherWaiting = $this->otherJobsWaiting();
        $plan = SearchBatchYield::plan(
            $otherWaiting,
            (int) config('serik.search_sync.max_batches_per_job', 20),
            (int) config('serik.search_sync.max_seconds_per_job', 240),
            filter_var(config('serik.search_sync.yield_to_other_low_jobs', true), FILTER_VALIDATE_BOOLEAN),
            (int) config('serik.search_sync.busy_max_batches', 1),
            (int) config('serik.search_sync.busy_max_seconds', 20),
            (int) config('serik.search_sync.yield_delay_seconds', 5),
        );
        $maxBatches = $plan['max_batches'];
        $deadline = microtime(true) + $plan['max_seconds'];

        try {
            while ($sync->pendingCount() > 0 && $batches < $maxBatches && microtime(true) < $deadline) {
                $stats = $sync->processNextBatch();
                $batches++;

                if (($stats['property_count'] ?? 0) === 0 && ($stats['remaining_pending'] ?? 0) === 0) {
                    break;
                }
            }
        } catch (Throwable $e) {
            SerikSafeLog::write('warning', '[SearchBatchJob] batch drain failed', [
                'attempt' => $this->attempts(),
                'remaining_pending' => $sync->pendingCount(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        } finally {
            $lock->release();
        }

        if ($sync->pendingCount() > 0) {
            $delay = $plan['continuation_delay_seconds'];
            SerikSafeLog::write('info', '[SearchBatchJob] bounded drain yielding continuation', [
                'batches' => $batches,
                'remaining_pending' => $sync->pendingCount(),
                'other_jobs_waiting' => $otherWaiting,
                'continuation_delay_seconds' => $delay,
            ]);
            $next = self::dispatch();
            if ($delay > 0) {
                $next->delay(now()->addSeconds($delay));
            }

            return;
        }

        $sync->releaseDispatchGuard();
    }

    public function failed(?Throwable $e): void
    {
        SerikSafeLog::write('error', '[SearchBatchJob] batch drain permanently failed', [
            'error' => $e?->getMessage(),
        ]);

        $sync = app(PropertySearchSync::class);
        $message = (string) ($e?->getMessage() ?? '');

        // Autoload/bootstrap issue — retrying will never succeed until deploy fixes workers.
        if (str_contains($message, 'Property') && str_contains($message, 'not found')) {
            SerikSafeLog::write('warning', '[SearchBatchJob] Property model missing — holding pending IDs, no auto-recovery dispatch', [
                'pending_count' => $sync->pendingCount(),
            ]);
            $sync->releaseDispatchGuard();

            return;
        }

        if ($sync->pendingCount() === 0) {
            $sync->releaseDispatchGuard();

            return;
        }

        if ($sync->isMeilisearchCircuitOpen()) {
            SerikSafeLog::write('warning', '[SearchBatchJob] permanent failure held by Meilisearch cooldown', [
                'pending_count' => $sync->pendingCount(),
                'retry_after_seconds' => $sync->meilisearchRetryAfterSeconds(),
            ]);

            return;
        }

        $sync->releaseDispatchGuard();
        $sync->dispatchWorkerIfNeeded('permanent_failure_recovery');
    }

    /**
     * Jobs already waiting on this queue, excluding SearchBatchJob itself.
     * The row reserved for the running job stays out of the count.
     */
    private function otherJobsWaiting(): int
    {
        try {
            if (! Schema::hasTable('jobs')) {
                return 0;
            }

            $queue = is_string($this->queue) && $this->queue !== ''
                ? $this->queue
                : SerikQueue::search();

            return (int) DB::table('jobs')
                ->where('queue', $queue)
                ->where('payload', 'not like', '%SearchBatchJob%')
                ->where('available_at', '<=', time())
                ->whereNull('reserved_at')
                ->count();
        } catch (Throwable) {
            return 0;
        }
    }
}
