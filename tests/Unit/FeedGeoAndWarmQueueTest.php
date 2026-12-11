<?php

namespace Tests\Unit;

use App\Http\Middleware\GeoBlockMiddleware;
use App\Support\VisitorCountry;
use Botble\RssFeed\Supports\RssFeed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;
use Theme\homzen\Supports\TrebPropertyHelper;

class FeedGeoAndWarmQueueTest extends TestCase
{
    public function test_feed_enclosure_length_does_not_open_a_socket(): void
    {
        require_once base_path('platform/plugins/rss-feed/src/Supports/RssFeed.php');

        $started = microtime(true);
        $size = (new RssFeed())->remoteFilesize('http://10.255.255.1/listing.jpg');
        $elapsed = microtime(true) - $started;

        $this->assertSame(0, $size);
        $this->assertLessThan(1.0, $elapsed);
    }

    public function test_property_rooms_query_uses_listing_key_only(): void
    {
        $urls = TrebPropertyHelper::propertyRoomsUrls('X13158626');

        $this->assertCount(1, $urls);
        $this->assertStringContainsString('ListingKey', $urls[0]);
        $this->assertStringContainsString('X13158626', $urls[0]);
        $this->assertStringNotContainsString('ResourceRecordKey', $urls[0]);
        $this->assertStringContainsString('/odata/PropertyRooms?', $urls[0]);
    }

    public function test_property_feed_query_walks_the_primary_key(): void
    {
        $source = file_get_contents(base_path('platform/plugins/rss-feed/src/Http/Controllers/RssFeedController.php'));
        $start = strpos($source, "case 'properties':");
        $end = strpos($source, "case 'projects':");
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $block = substr($source, $start, $end - $start);

        $this->assertStringContainsString("orderByDesc('re_properties.id')", $block);
        $this->assertStringContainsString('->limit(20)', $block);
        $this->assertStringContainsString("forceIndex('PRIMARY')", $block);
        $this->assertStringContainsString("PropertyStatusEnum::SELLING", $block);
        $this->assertStringNotContainsString('->active()', $block);
        $this->assertStringNotContainsString('->residential()', $block);
        $this->assertStringNotContainsString('is_featured', $block);
        $this->assertStringNotContainsString('get_headers', $block);
        $this->assertStringNotContainsString('remoteFilesize', $block);
        $this->assertStringContainsString('substr($raw, 0, 500)', $block);
    }

    public function test_geo_block_does_not_call_a_country_api_on_the_request(): void
    {
        config(['serik.geo_block.enabled' => true]);
        config(['queue.default' => 'database']);
        Cache::flush();
        Http::fake();
        Bus::fake();

        $request = Request::create('/feed/properties', 'GET', [], [], [], [
            'REMOTE_ADDR' => '8.8.8.8',
        ]);

        $response = (new GeoBlockMiddleware())->handle($request, function () {
            return response('ok', 200);
        });

        $this->assertSame(200, $response->getStatusCode());
        Http::assertNothingSent();
        Bus::assertDispatched(\Illuminate\Queue\CallQueuedClosure::class);

        Cache::put(VisitorCountry::cacheKey('8.8.8.8'), 'RU', 60);
        $blocked = (new GeoBlockMiddleware())->handle($request, function () {
            return response('ok', 200);
        });
        $this->assertSame(403, $blocked->getStatusCode());

        Cache::put(VisitorCountry::cacheKey('8.8.8.8'), 'CA', 60);
        $allowed = (new GeoBlockMiddleware())->handle($request, function () {
            return response('ok', 200);
        });
        $this->assertSame(200, $allowed->getStatusCode());
        Http::assertNothingSent();
    }

    public function test_thin_detail_hydrate_is_queued_once_per_listing(): void
    {
        config(['queue.default' => 'database']);
        Cache::flush();
        Bus::fake();

        $property = new ReflectionProperty(TrebPropertyHelper::class, 'scheduledThinHydrates');
        $property->setAccessible(true);
        $property->setValue(null, []);

        $method = new ReflectionMethod(TrebPropertyHelper::class, 'scheduleThinDetailHydrate');
        $method->setAccessible(true);
        $method->invoke(null, 'X2789356');

        $property->setValue(null, []);
        $method->invoke(null, 'X2789356');

        Bus::assertDispatchedTimes(\Illuminate\Queue\CallQueuedClosure::class, 1);
    }
}
