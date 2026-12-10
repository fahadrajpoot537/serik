<?php

namespace App\Jobs;

use App\Services\Census\CanadaCensusService;
use App\Support\SerikQueue;
use Botble\RealEstate\Models\Property;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pre-build census:property:{id}:v14 off the request path so the next page view SSR-paints metrics.
 */
class WarmPropertyCensusJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [15, 60];

    public int $timeout = 100;

    public int $uniqueFor = 604800;

    public function __construct(public int $propertyId)
    {
        $this->onQueue(SerikQueue::cacheRefresh());
    }

    public static function queuedKey(int $propertyId): string
    {
        return 'census:warm-queued:' . $propertyId;
    }

    /**
     * One outstanding job per property. Off unless SERIK_CENSUS_QUEUE_WARM=true,
     * because cache-refresh has no worker and a 10-minute unique lock was
     * inserting a new row on every later page view.
     */
    public static function dispatchOnce(int $propertyId): bool
    {
        if ($propertyId < 1 || ! config('serik.census_queue_warm', false)) {
            return false;
        }

        if (config('queue.default') === 'sync') {
            return false;
        }

        if (! Cache::add(self::queuedKey($propertyId), 1, now()->addDays(7))) {
            return false;
        }

        try {
            self::dispatch($propertyId);

            return true;
        } catch (Throwable $e) {
            Cache::forget(self::queuedKey($propertyId));

            throw $e;
        }
    }

    public function uniqueId(): string
    {
        return 'warm-property-census:' . $this->propertyId;
    }

    public function handle(CanadaCensusService $census): void
    {
        try {
            $property = Property::query()->find($this->propertyId);
            if ($property) {
                $census->getPropertyCensusData($property);
            }
        } finally {
            Cache::forget('census:computing:' . $this->propertyId);
            Cache::forget(self::queuedKey($this->propertyId));
        }
    }

    public function failed(?Throwable $e): void
    {
        Cache::forget(self::queuedKey($this->propertyId));
        Log::warning('census.warm_job_failed', [
            'property_id' => $this->propertyId,
            'message' => $e?->getMessage(),
        ]);
    }
}
