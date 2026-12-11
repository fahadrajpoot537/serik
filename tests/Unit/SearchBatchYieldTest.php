<?php

namespace Tests\Unit;

use App\Support\SearchBatchYield;
use PHPUnit\Framework\TestCase;

class SearchBatchYieldTest extends TestCase
{
    public function test_an_empty_low_queue_keeps_the_full_drain_slice(): void
    {
        $plan = SearchBatchYield::plan(0, 20, 240);

        $this->assertSame(20, $plan['max_batches']);
        $this->assertSame(240, $plan['max_seconds']);
        $this->assertSame(0, $plan['continuation_delay_seconds']);
    }

    public function test_waiting_low_jobs_do_not_shrink_the_search_drain(): void
    {
        $plan = SearchBatchYield::plan(309, 20, 240, true, 1, 20, 5);

        $this->assertSame(20, $plan['max_batches']);
        $this->assertSame(240, $plan['max_seconds']);
        $this->assertSame(0, $plan['continuation_delay_seconds']);
    }

    public function test_yield_can_be_turned_off(): void
    {
        $plan = SearchBatchYield::plan(4, 20, 240, false);

        $this->assertSame(20, $plan['max_batches']);
        $this->assertSame(240, $plan['max_seconds']);
        $this->assertSame(0, $plan['continuation_delay_seconds']);
    }
}
