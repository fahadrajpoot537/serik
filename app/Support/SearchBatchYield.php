<?php

namespace App\Support;

/**
 * How long one SearchBatchJob may run.
 *
 * A delayed continuation is what lets the single worker pop a low-queue job.
 * Those jobs include AMP warm closures that hold the process for a long HTTP
 * call, so the next search slice never starts. Pending dropped by one batch
 * (50 rows) while low grew. The drain keeps the full slice and requeues
 * immediately. $otherJobsWaiting is accepted so existing callers stay valid.
 */
final class SearchBatchYield
{
    /**
     * @return array{max_batches: int, max_seconds: int, continuation_delay_seconds: int}
     */
    public static function plan(
        int $otherJobsWaiting,
        int $maxBatches,
        int $maxSeconds,
        bool $yield = false,
        int $busyBatches = 1,
        int $busySeconds = 20,
        int $delaySeconds = 5,
    ): array {
        $maxBatches = max(1, $maxBatches);
        $maxSeconds = max(30, min(270, $maxSeconds));

        // $otherJobsWaiting, $yield, and the busy limits stay in the signature
        // so config can still be passed. They must not shrink this slice.
        unset($otherJobsWaiting, $yield, $busyBatches, $busySeconds, $delaySeconds);

        return [
            'max_batches' => $maxBatches,
            'max_seconds' => $maxSeconds,
            'continuation_delay_seconds' => 0,
        ];
    }
}
