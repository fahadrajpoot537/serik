<?php

namespace Tests\Unit;

use App\Support\MlsStatus;
use Tests\TestCase;
use Theme\homzen\Supports\TrebPropertyHelper;

class ListingHistoryUnitMatchTest extends TestCase
{
    public function test_freehold_basement_unit_labels_match_the_same_room(): void
    {
        $this->assertTrue(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'UNIT A bsmt'));
        $this->assertTrue(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Suite A bsmt'));
        $this->assertTrue(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Unit A, bsmt'));
        $this->assertTrue(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Bsmt Suite A'));
        $this->assertTrue(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Bsmt Unit A'));
        $this->assertTrue(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Suite A'));
    }

    public function test_other_units_at_the_same_house_do_not_match(): void
    {
        $this->assertFalse(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Main Floor'));
        $this->assertFalse(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Suite AA'));
        $this->assertFalse(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Entire Basement'));
        $this->assertFalse(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Basement'));
        $this->assertFalse(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', 'Bsmt'));
        $this->assertFalse(TrebPropertyHelper::historyUnitsMatch('Unit A bsmt', ''));
    }

    public function test_condo_unit_tokens_still_match_after_normalization(): void
    {
        $this->assertTrue(TrebPropertyHelper::historyUnitsMatch('805', 'Unit 805'));
        $this->assertTrue(TrebPropertyHelper::historyUnitsMatch('C7', 'C-7'));
        $this->assertFalse(TrebPropertyHelper::historyUnitsMatch('805', '806'));
    }

    public function test_display_address_recovers_freehold_unit_labels(): void
    {
        $this->assertSame(
            'Unit A bsmt',
            TrebPropertyHelper::historyUnitFromRecord([
                'UnparsedAddress' => 'Unit A bsmt - 23 Pineway BLVD Boulevard',
            ])
        );
        $this->assertSame(
            'Main Floor',
            TrebPropertyHelper::historyUnitFromRecord([
                'address' => 'Main Floor - 23 Pineway Blvd Boulevard',
            ])
        );
    }

    public function test_expired_lease_listing_is_labeled_expired(): void
    {
        $resolved = MlsStatus::resolve('Expired', [
            'transaction_type' => 'For Lease',
            'expire_date' => '2026-09-30',
        ]);

        $this->assertSame('Expired', $resolved['display_label']);
        $this->assertTrue($resolved['is_delisted']);
        $this->assertFalse($resolved['is_leased']);
        $this->assertNotSame('For Lease', $resolved['display_label']);
        $this->assertNotSame('Leased', $resolved['display_label']);
    }
}
