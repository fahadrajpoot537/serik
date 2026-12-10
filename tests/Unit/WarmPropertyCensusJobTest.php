<?php

namespace Tests\Unit;

use App\Jobs\WarmPropertyCensusJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class WarmPropertyCensusJobTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'serik.census_queue_warm' => true,
            'queue.default' => 'database',
        ]);
    }

    public function test_queue_warm_stays_off_unless_enabled(): void
    {
        Bus::fake();
        config(['serik.census_queue_warm' => false]);

        $this->assertFalse(WarmPropertyCensusJob::dispatchOnce(42));
        Bus::assertNothingDispatched();
    }

    public function test_one_property_is_queued_once_until_the_guard_expires(): void
    {
        Bus::fake();

        $this->assertTrue(WarmPropertyCensusJob::dispatchOnce(42));
        $this->assertFalse(WarmPropertyCensusJob::dispatchOnce(42));
        $this->assertTrue(WarmPropertyCensusJob::dispatchOnce(43));

        Bus::assertDispatchedTimes(WarmPropertyCensusJob::class, 2);
    }

    public function test_a_finished_or_failed_job_clears_the_guard(): void
    {
        Cache::put(WarmPropertyCensusJob::queuedKey(7), 1, 60);

        (new WarmPropertyCensusJob(7))->failed(null);

        $this->assertFalse(Cache::has(WarmPropertyCensusJob::queuedKey(7)));
    }
}
