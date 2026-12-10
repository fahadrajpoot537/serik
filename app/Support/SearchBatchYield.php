<?php

namespace App\Support;

/**
 * How long SearchBatchJob may hold the low worker before other low-queue jobs run.
 *
 * An empty low queue keeps the full slice and an immediate continuation, so the
 * search backlog still drains. Waiting jobs shrink the slice and delay the
 * continuation so the worker pops them next.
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
        bool $yield = true,
        int $busyBatches = 1,
        int $busySeconds = 20,
        int $delaySeconds = 5,
    ): array {
        $maxBatches = max(1, $maxBatches);
        $maxSeconds = max(30, min(270, $maxSeconds));

        if ($otherJobsWaiting <= 0 || ! $yield) {
            return [
                'max_batches' => $maxBatches,
                'max_seconds' => $maxSeconds,
                'continuation_delay_seconds' => 0,
            ];
        }

        return [
            'max_batches' => min($maxBatches, max(1, $busyBatches)),
            'max_seconds' => min($maxSeconds, max(5, $busySeconds)),
            'continuation_delay_seconds' => max(1, $delaySeconds),
        ];
    }
}
