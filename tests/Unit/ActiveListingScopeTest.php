<?php

namespace Tests\Unit;

use App\Support\MlsStatus;
use Tests\TestCase;

class ActiveListingScopeTest extends TestCase
{
    public function test_active_feed_statuses_are_public_active(): void
    {
        foreach (MlsStatus::activeQueryValues() as $status) {
            $this->assertTrue(MlsStatus::isPublicActive($status, ['transaction_type' => 'For Sale']), $status);
            $this->assertTrue(MlsStatus::isPublicActive($status, ['transaction_type' => 'For Lease']), $status);
        }
    }

    public function test_sold_leased_expired_terminated_and_suspended_are_not_public_active(): void
    {
        foreach (['Sold', 'Leased', 'Expired', 'Terminated', 'Suspended', 'Withdrawn', 'Cancelled', 'Deal Fell Through', 'Unavailable', ''] as $status) {
            $this->assertFalse(MlsStatus::isPublicActive($status, ['transaction_type' => 'For Lease']), $status === '' ? '(blank)' : $status);
        }
    }

    public function test_homepage_filter_keeps_active_cards_and_drops_off_market_cards(): void
    {
        $activeSale = $this->listing('New', 'For Sale');
        $activeLease = $this->listing('Price Change', 'For Lease');
        $sold = $this->listing('Sold', 'For Sale');
        $leased = $this->listing('Leased', 'For Lease');
        $expired = $this->listing('Expired', 'For Sale');
        $terminated = $this->listing('Terminated', 'For Lease');
        $suspended = $this->listing('Suspended', 'For Sale');

        $kept = collect([$activeSale, $activeLease, $sold, $leased, $expired, $terminated, $suspended])
            ->filter(fn (object $property) => MlsStatus::isPublicActiveProperty($property))
            ->values();

        $this->assertCount(2, $kept);
        $this->assertSame(['New', 'Price Change'], $kept->pluck('MlsStatus')->all());
        $this->assertFalse(MlsStatus::isPublicActiveProperty($sold));
        $this->assertFalse(MlsStatus::isPublicActiveProperty($leased));
        $this->assertFalse(MlsStatus::isPublicActiveProperty($expired));
        $this->assertFalse(MlsStatus::isPublicActiveProperty($terminated));
        $this->assertFalse(MlsStatus::isPublicActiveProperty($suspended));
    }

    public function test_homepage_and_detail_share_the_active_scope_and_status_cache_bump(): void
    {
        $action = file_get_contents(base_path('app/Actions/HomepageFeaturedPropertiesAction.php'));
        $observer = file_get_contents(base_path('app/Observers/PropertyHomepageCacheObserver.php'));
        $detail = file_get_contents(base_path('platform/plugins/real-estate/src/Services/HandleFrontPages.php'));
        $header = file_get_contents(base_path('platform/themes/homzen/views/real-estate/single-layouts/partials/header.blade.php'));
        $builder = file_get_contents(base_path('platform/plugins/real-estate/src/QueryBuilders/PropertyBuilder.php'));

        $this->assertStringContainsString('mlsActive()', $action);
        $this->assertStringContainsString('isPublicActiveListing()', $action);
        $this->assertStringContainsString('overlayStoredStatus', $action);
        $this->assertStringNotContainsString('overlayCachedStatus', $action);
        $this->assertStringContainsString('HomepageResponseCache::bump()', $observer);
        $this->assertStringContainsString("wasChanged('MlsStatus')", $observer);
        $this->assertStringContainsString('overlayCachedStatus', $detail);
        $this->assertStringContainsString('MlsStatus::forProperty($model)', $header);
        $this->assertStringContainsString('MlsStatus::activeQueryValues()', $builder);
        $this->assertStringNotContainsString('C13595572', $action);
    }

    private function listing(string $status, string $transaction): object
    {
        return (object) [
            'MlsStatus' => $status,
            'TransactionType' => $transaction,
            'expire_date' => null,
        ];
    }
}
