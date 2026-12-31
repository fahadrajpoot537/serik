<?php

namespace Tests\Unit;

use App\Support\AmpListingStatusSync;
use Tests\TestCase;

class AmpListingStatusSyncTest extends TestCase
{
    public function test_status_mismatch_is_detected_without_inventing_a_blank_amp_status(): void
    {
        $this->assertTrue(AmpListingStatusSync::differs('Leased', 'New'));
        $this->assertTrue(AmpListingStatusSync::differs('Terminated', 'Price Change'));
        $this->assertFalse(AmpListingStatusSync::differs('Leased', 'Leased'));
        $this->assertFalse(AmpListingStatusSync::differs('leased', 'Leased'));
        $this->assertFalse(AmpListingStatusSync::differs('', 'New'));
        $this->assertFalse(AmpListingStatusSync::differs(null, 'New'));
    }

    public function test_live_import_keeps_updating_existing_rows_after_the_new_listing_cap(): void
    {
        $api = file_get_contents(base_path('platform/plugins/real-estate/src/Http/Controllers/API/PropertyController.php'));
        $schedule = file_get_contents(base_path('bootstrap/app.php'));

        $this->assertStringContainsString('Keep paging after the new-listing cap', $api);
        $this->assertStringContainsString('function syncStaleLocalListingStatuses', $api);
        $this->assertStringContainsString('serik:sync-stale-status', $schedule);
        $this->assertStringContainsString('serik:sync-sold', $schedule);
        $console = file_get_contents(base_path('routes/console.php'));
        $this->assertStringContainsString('serik:repair-listing-status', $console);
        $this->assertStringContainsString('markListingRemovedFromFeed', $api);
        $this->assertStringContainsString('fetchAmpPropertiesByKeysDetailed', $api);
        $helper = file_get_contents(base_path('platform/themes/homzen/src/Supports/TrebPropertyHelper.php'));
        $this->assertStringContainsString('fetchAmpPropertyByKeyDetailed', $helper);
        $sync = file_get_contents(base_path('app/Support/AmpListingStatusSync.php'));
        $this->assertStringContainsString('function overlayStoredStatus', $sync);
        $this->assertStringContainsString('loadStoredAmpSnapshot', $sync);
        $this->assertStringNotContainsString('fetchTaxFactsFromAmp', $sync);
        $this->assertStringContainsString('ListingKey eq is required to see leased, expired, and terminated rows', $helper);
        $this->assertStringContainsString("'--max-runtime' => 240", $schedule);
        $console = file_get_contents(base_path('routes/console.php'));
        $this->assertStringContainsString('@set_time_limit(0);', $console);
        $this->assertStringContainsString('{--max-runtime=240 : Stop cleanly after N seconds and resume next run}', $console);
        $this->assertStringNotContainsString(
            "if (\$maxNew > 0 && count(\$newPropertyIds) >= \$maxNew) {\n                    \$stoppedEarly = true;\n                    break;",
            $api
        );
    }
}
