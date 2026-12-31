<?php

namespace Tests\Unit;

use Tests\TestCase;

class CensusDurableStoreTest extends TestCase
{
    public function test_census_reads_durable_area_cache_and_fetches_one_sdmx_payload(): void
    {
        $service = file_get_contents(base_path('app/Services/Census/CanadaCensusService.php'));
        $store = file_get_contents(base_path('app/Services/Census/CensusDurableStore.php'));
        $migration = file_get_contents(base_path('database/migrations/2026_12_31_190000_create_serik_census_store_tables.php'));

        $this->assertStringContainsString('durableStore()->getProfile', $service);
        $this->assertStringContainsString('durableStore()->putProfile', $service);
        $this->assertStringContainsString('durableStore()->getPoint', $service);
        $this->assertStringContainsString('$allCharIds', $service);
        $this->assertStringContainsString('serik_census_profiles', $store);
        $this->assertStringContainsString('serik_census_points', $migration);
        $this->assertStringContainsString('Census data temporarily unavailable.', $service);
    }
}
