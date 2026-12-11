<?php

namespace App\Jobs;

use App\Support\CommunityIndexGate;
use App\Support\SerikQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Builds /api/v1/community-index off the web request.
 * The high worker is already running. The search worker is not this queue.
 * The 5-minute scheduler is not involved.
 */
class RebuildCommunityIndexJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct()
    {
        $this->onQueue(SerikQueue::high());
    }

    public function handle(): void
    {
        @set_time_limit(0);

        try {
            CommunityIndexGate::rebuild();
        } catch (Throwable $e) {
            Log::error('[community-index] build failed', [
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);

            throw $e;
        }
    }

    public function failed(?Throwable $e): void
    {
        Log::error('[community-index] build failed', [
            'error' => mb_substr((string) $e?->getMessage(), 0, 500),
        ]);
    }
}
