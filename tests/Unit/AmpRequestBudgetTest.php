<?php

namespace Tests\Unit;

use App\Support\AmpRequestBudget;
use PHPUnit\Framework\TestCase;

class AmpRequestBudgetTest extends TestCase
{
    protected function tearDown(): void
    {
        AmpRequestBudget::reset();
        parent::tearDown();
    }

    public function test_short_budget_caps_timeout_and_attempts(): void
    {
        AmpRequestBudget::useShort();

        $this->assertSame(3, AmpRequestBudget::timeout(30));
        $this->assertSame(3, AmpRequestBudget::timeout(3));
        $this->assertSame(1, AmpRequestBudget::attempts(3));
    }

    public function test_normal_budget_keeps_the_caller_values(): void
    {
        $this->assertSame(12, AmpRequestBudget::timeout(12));
        $this->assertSame(3, AmpRequestBudget::attempts(3));
    }
}
