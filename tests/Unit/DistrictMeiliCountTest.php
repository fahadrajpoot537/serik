<?php

namespace Tests\Unit;

use App\Support\DistrictMeiliCount;
use PHPUnit\Framework\TestCase;

class DistrictMeiliCountTest extends TestCase
{
    public function test_meili_down_does_not_agree(): void
    {
        $this->assertFalse(DistrictMeiliCount::agrees(null, 1000, 0.5));
    }

    public function test_meili_behind_mysql_does_not_agree(): void
    {
        $this->assertFalse(DistrictMeiliCount::agrees(400, 1000, 0.5));
        $this->assertFalse(DistrictMeiliCount::agrees(0, 1000, 0.5));
    }

    public function test_meili_within_half_of_mysql_agrees(): void
    {
        $this->assertTrue(DistrictMeiliCount::agrees(500, 1000, 0.5));
        $this->assertTrue(DistrictMeiliCount::agrees(1400, 1000, 0.5));
        $this->assertTrue(DistrictMeiliCount::agrees(0, 0, 0.5));
    }

    public function test_default_bar_is_95_percent_of_mysql(): void
    {
        $this->assertSame(0.95, DistrictMeiliCount::configuredRatio());
        $this->assertFalse(DistrictMeiliCount::agrees(949, 1000));
        $this->assertTrue(DistrictMeiliCount::agrees(950, 1000));
    }
}
