<?php

namespace App\Jobs;

use App\Support\CommunityIndexGate;
use App\Support\SerikQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Builds /api/v1/community-index off the web request.
 * The high worker is already running. The search worker is not this queue.
 * The 5-minute scheduler is not involved.
 */
class RebuildCommunityIndexJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * The high worker is started with --timeout=200. This job must finish
     * before that kill, including the 90s MySQL statement cap.
     */
    public const WORKER_TIMEOUT_SECONDS = 200;

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 180;

    public function __construct()
    {
        $this->onQueue(SerikQueue::high());
    }

    public function uniqueId(): string
    {
        return 'serik-community-index';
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
        CommunityIndexGate::releaseRebuildLock();
        Log::error('[community-index] build failed', [
            'error' => mb_substr((string) $e?->getMessage(), 0, 500),
        ]);
    }
}
