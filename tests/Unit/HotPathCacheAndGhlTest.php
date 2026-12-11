<?php

namespace Tests\Unit;

use App\Jobs\ProcessGhlMlsSyncTaskJob;
use App\Models\GhlMlsSyncTask;
use App\Services\GoHighLevel\GoHighLevelHttpClient;
use App\Services\GoHighLevel\GoHighLevelPermanentException;
use App\Services\GoHighLevel\GoHighLevelShowingFieldMapper;
use App\Services\GoHighLevel\GoHighLevelShowingObjectMapper;
use App\Services\GoHighLevel\GoHighLevelShowingObjectRepository;
use App\Services\GoHighLevel\GoHighLevelShowingSyncService;
use App\Services\GoHighLevel\GoHighLevelMlsPendingService;
use App\Support\OntarioSeoPageCache;
use Illuminate\Http\Request;
use Theme\homzen\Supports\TrebPropertyHelper;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class HotPathCacheAndGhlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['serik.ontario_serve_stale' => true]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_listing_history_and_price_changes_skip_remote_amp(): void
    {
        $this->assertTrue(TrebPropertyHelper::requestSkipsRemoteAmp(Request::create('/api/v1/listing-history/W1', 'GET')));
        $this->assertTrue(TrebPropertyHelper::requestSkipsRemoteAmp(Request::create('/api/v1/price-changes/W1', 'GET')));
        $this->assertFalse(TrebPropertyHelper::requestSkipsRemoteAmp(Request::create('/api/v1/map-properties', 'GET')));
    }

    public function test_district_sql_uses_json_until_the_lookup_columns_exist(): void
    {
        require_once base_path('platform/plugins/real-estate/src/Services/PropertySearchService.php');

        Schema::dropIfExists('meta_boxes');
        Schema::create('meta_boxes', function ($table): void {
            $table->id();
            $table->string('meta_key')->nullable();
            $table->text('meta_value')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_type')->nullable();
        });

        config(['scout.driver' => 'collection']);

        $service = new \Botble\RealEstate\Services\PropertySearchService();
        $service->forgetAmpLookupColumns();

        $this->assertFalse($service->hasAmpLookupColumns());
        $this->assertNull($service->countIndexedDistrictListings('Etobicoke'));
        $this->assertFalse($service->districtMeiliIsCurrent('Etobicoke'));

        $sql = $service->districtCityMatchSql(['Toronto W01', 'Toronto W10']);
        $this->assertStringContainsString('JSON_EXTRACT', $sql);
        $this->assertStringNotContainsString('amp_city', $sql);

        Schema::table('meta_boxes', function ($table): void {
            $table->string('amp_city')->nullable();
            $table->string('amp_region')->nullable();
        });
        $service->forgetAmpLookupColumns();

        $this->assertTrue($service->hasAmpLookupColumns());
        $indexed = $service->districtCityMatchSql(['Toronto W01']);
        $this->assertStringContainsString('amp_city', $indexed);
        $this->assertStringNotContainsString('JSON_EXTRACT', $indexed);
    }

    public function test_district_meili_filter_is_a_city_in_list(): void
    {
        require_once base_path('platform/plugins/real-estate/src/Services/PropertySearchService.php');
        $service = new \Botble\RealEstate\Services\PropertySearchService();
        $method = new ReflectionMethod($service, 'buildFilters');
        $method->setAccessible(true);

        $filter = $method->invoke($service, [
            'cities' => ['Toronto W01', 'Toronto W10'],
        ]);

        $this->assertStringContainsString('city IN [', $filter);
        $this->assertStringContainsString('"Toronto W01"', $filter);
        $this->assertStringContainsString('"Toronto W10"', $filter);
    }

    public function test_ontario_stale_html_is_served_and_one_refresh_is_queued(): void
    {
        Bus::fake();
        $request = Request::create('/ontario/etobicoke-houses-for-sale', 'GET');
        $key = OntarioSeoPageCache::key($request, 'etobicoke-houses-for-sale', ':anon');
        $this->assertNotNull($key);

        OntarioSeoPageCache::put($key, '<html>etobicoke</html>');
        Cache::forget($key);

        $this->assertNull(OntarioSeoPageCache::get($key));
        $this->assertSame('<html>etobicoke</html>', OntarioSeoPageCache::getStale($key));

        OntarioSeoPageCache::queueRefresh($request, 'etobicoke-houses-for-sale');
        OntarioSeoPageCache::queueRefresh($request, 'etobicoke-houses-for-sale');

        Bus::assertDispatchedTimes(\App\Jobs\RebuildOntarioSeoPageJob::class, 1);
    }

    public function test_unresolved_mls_is_not_queued_again_and_the_showing_row_stays(): void
    {
        $this->makeTaskTable();

        $mapper = Mockery::mock(GoHighLevelShowingFieldMapper::class);
        $mapper->shouldReceive('hasLocalProperty')->andReturn(false);
        $mapper->shouldReceive('isUnresolvedMiss')->andReturnUsing(
            function (string $mls, ?string $lastError, ?string $status): bool {
                return $status === GhlMlsSyncTask::STATUS_UNRESOLVED
                    || str_starts_with((string) $lastError, 'Property not found for MLS ');
            }
        );
        $this->app->instance(GoHighLevelShowingFieldMapper::class, $mapper);

        $pending = app(GoHighLevelMlsPendingService::class);
        $task = $pending->enqueue('showing-1', 'W13585264', 'loc', [], 'showing-1');
        $task->showing_record_id = 'showing-1';
        $task->status = GhlMlsSyncTask::STATUS_UNRESOLVED;
        $task->last_error = 'Property not found for MLS W13585264';
        $task->mapped_fields = ['address' => 'keep me'];
        $task->save();

        $again = $pending->enqueue('showing-1', 'W13585264', 'loc', [], 'showing-1');

        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $again->status);
        $this->assertSame('Property not found for MLS W13585264', $again->last_error);
        $this->assertSame('keep me', $again->mapped_fields['address'] ?? null);
        $this->assertSame('showing-1', $again->showing_record_id);
    }

    public function test_property_not_found_is_stored_as_unresolved_once(): void
    {
        $this->makeTaskTable();

        $sync = new GoHighLevelShowingSyncService(
            Mockery::mock(GoHighLevelHttpClient::class),
            Mockery::mock(GoHighLevelShowingObjectMapper::class),
            Mockery::mock(GoHighLevelShowingObjectRepository::class),
        );

        $task = GhlMlsSyncTask::query()->create([
            'contact_id' => 'showing-2',
            'mls_number' => 'C13751240',
            'showing_record_id' => 'showing-2',
            'status' => GhlMlsSyncTask::STATUS_PENDING,
            'external_key' => 'showing:showing-2:C13751240',
            'attempts' => 1,
            'mapped_fields' => ['mls_number' => 'C13751240'],
        ]);

        $sync->markFailed($task, new GoHighLevelPermanentException('Property not found for MLS C13751240'));
        $sync->markFailed($task->fresh(), new GoHighLevelPermanentException('Property not found for MLS C13751240'));

        $fresh = $task->fresh();
        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $fresh->status);
        $this->assertSame('C13751240', $fresh->mapped_fields['mls_number']);
        $this->assertSame('showing-2', $fresh->showing_record_id);
    }

    public function test_poll_and_webhook_do_not_retry_a_missing_mls(): void
    {
        $this->makeTaskTable();
        config(['gohighlevel.mls_sync.enabled' => true]);

        $http = Mockery::mock(GoHighLevelHttpClient::class);
        $http->shouldReceive('enabled')->andReturn(true);
        $mapper = Mockery::mock(GoHighLevelShowingObjectMapper::class);
        $mapper->shouldReceive('mapFromMls')
            ->once()
            ->andThrow(new GoHighLevelPermanentException('Property not found for MLS X2789356'));
        $sync = new GoHighLevelShowingSyncService(
            $http,
            $mapper,
            Mockery::mock(GoHighLevelShowingObjectRepository::class),
        );
        $pending = app(GoHighLevelMlsPendingService::class);

        $task = $pending->enqueue('', 'X2789356', null, [], 'rec-x2789356');
        try {
            $sync->processTask($task);
        } catch (GoHighLevelPermanentException $e) {
            $sync->markFailed($task, $e);
        }

        $again = $pending->enqueue('', 'X2789356', null, [], 'rec-x2789356');
        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $again->status);
        $returned = $sync->processTask($again->fresh());
        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $returned->status);
        $this->assertSame(1, (int) $returned->attempts);

        // The old poll reset a remembered miss back to pending and cleared the error.
        $again->status = GhlMlsSyncTask::STATUS_PENDING;
        $again->last_error = null;
        $again->save();

        $reset = $pending->enqueue('other-contact', 'X2789356', null, [], 'rec-x2789356');
        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $reset->status);
        $this->assertSame('Property not found for MLS X2789356', $reset->last_error);

        Bus::fake();
        $pending->dispatchSyncJob($reset);
        Bus::assertNotDispatched(\App\Jobs\ProcessGhlMlsSyncTaskJob::class);

        $second = $sync->processTask($reset->fresh());
        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $second->status);
    }

    public function test_unresolved_status_does_not_log_property_not_found(): void
    {
        $this->makeTaskTable();
        config(['services.gohighlevel.enabled' => true]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message . ' ' . json_encode($event->context);
        });

        $task = GhlMlsSyncTask::query()->create([
            'contact_id' => 'rec-x5277830',
            'mls_number' => 'X5277830',
            'showing_record_id' => 'rec-x5277830',
            'status' => GhlMlsSyncTask::STATUS_UNRESOLVED,
            'external_key' => 'showing:rec-x5277830:X5277830',
            'last_error' => 'Property not found for MLS X5277830',
            'attempts' => 4,
            'mapped_fields' => ['mls_number' => 'X5277830'],
        ]);

        $pending = app(GoHighLevelMlsPendingService::class);
        $again = $pending->enqueue('', 'X5277830', null, [], 'rec-x5277830');
        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $again->status);
        $this->assertSame('Property not found for MLS X5277830', $again->last_error);
        $this->assertSame(4, (int) $again->attempts);

        $objectMapper = Mockery::mock(GoHighLevelShowingObjectMapper::class);
        $objectMapper->shouldNotReceive('mapFromMls');
        $http = Mockery::mock(GoHighLevelHttpClient::class);
        $http->shouldReceive('enabled')->andReturn(true);
        $sync = new GoHighLevelShowingSyncService(
            $http,
            $objectMapper,
            Mockery::mock(GoHighLevelShowingObjectRepository::class),
        );
        $returned = $sync->processTask($again->fresh());
        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $returned->status);
        $this->assertSame(4, (int) $returned->attempts);

        $sync->markFailed(
            $returned->fresh(),
            new GoHighLevelPermanentException('Property not found for MLS X5277830')
        );

        $jobSync = Mockery::mock(GoHighLevelShowingSyncService::class);
        $jobSync->shouldNotReceive('processTask');
        $jobSync->shouldNotReceive('markFailed');
        $job = new ProcessGhlMlsSyncTaskJob((int) $task->id);
        $job->handle($jobSync);

        $objects = Mockery::mock(GoHighLevelShowingObjectRepository::class);
        $objects->shouldReceive('objectKey')->andReturn('custom_objects.showings');
        $objects->shouldReceive('listAllRecords')->once()->andReturn([[
            'id' => 'rec-x5277830',
            'properties' => ['mls_number' => 'X5277830'],
        ]]);
        $this->app->instance(GoHighLevelShowingObjectRepository::class, $objects);
        $this->app->instance(GoHighLevelShowingSyncService::class, $jobSync);
        Cache::put('treb_dla_office_phone_dir_v3', ['by_key' => [], 'by_name' => []], 600);

        $exit = Artisan::call('serik:ghl:sync-all-showings', [
            '--only-empty' => true,
            '--sync' => true,
            '--limit' => 1,
            '--page-size' => 1,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('Property not found', $output);
        $this->assertStringNotContainsString('FAIL', $output);
        $this->assertSame(GhlMlsSyncTask::STATUS_UNRESOLVED, $task->fresh()->status);
        $this->assertSame('X5277830', $task->fresh()->mapped_fields['mls_number']);
        $this->assertSame(
            [],
            array_values(array_filter(
                $logged,
                static fn (string $line): bool => str_contains($line, 'Property not found for MLS')
            ))
        );
    }

    private function makeTaskTable(): void
    {
        Schema::dropIfExists('ghl_mls_sync_tasks');
        Schema::create('ghl_mls_sync_tasks', function ($table): void {
            $table->id();
            $table->string('contact_id', 64);
            $table->string('mls_number', 64);
            $table->string('showing_record_id', 64)->nullable();
            $table->string('location_id', 64)->nullable();
            $table->string('status', 32)->default('pending');
            $table->string('external_key', 128)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->string('sync_hash', 64)->nullable();
            $table->json('source_payload')->nullable();
            $table->json('mapped_fields')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }
}
