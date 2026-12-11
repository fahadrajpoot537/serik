<?php

namespace Tests\Unit;

use App\Console\Commands\WarmCommunityIndexCommand;
use App\Http\Middleware\CommunityIndexGuardMiddleware;
use App\Jobs\RebuildCommunityIndexJob;
use App\Support\CommunityIndexGate;
use Illuminate\Bus\UniqueLock;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class CommunityIndexGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'serik.community_index.guard' => true,
            'serik.community_index.timeout_ms' => 4000,
            'serik.community_index.lock_seconds' => 30,
            'serik.community_index.wait_seconds' => 0,
            'serik.community_index.ttl' => 120,
            'serik.community_index.stale_ttl' => 300,
            'serik.community_index.failure_ttl' => 60,
            'serik.community_index.require_statement_timeout' => false,
            'queue.default' => 'database',
        ]);
        Cache::flush();
    }

    public function test_web_request_serves_stale_and_queues_one_rebuild(): void
    {
        Bus::fake();
        Cache::put(CommunityIndexGate::STALE_KEY, [
            ['n' => 'Mimico', 'c' => 'Toronto', 't' => 10],
            ['n' => 'null', 'c' => 'Kitchener', 't' => 2230],
        ], 300);

        $first = CommunityIndexGate::resolve();
        $second = CommunityIndexGate::resolve();

        $this->assertSame('STALE', $first['source']);
        $this->assertSame('STALE', $second['source']);
        $this->assertSame('Mimico', $first['rows'][0]['n']);
        $this->assertCount(1, $first['rows']);
        $this->assertNull(Cache::get(CommunityIndexGate::FRESH_KEY));
        Bus::assertDispatchedTimes(RebuildCommunityIndexJob::class, 1);
        Bus::assertDispatched(RebuildCommunityIndexJob::class, function (RebuildCommunityIndexJob $job): bool {
            return $job->queue === 'high';
        });
    }

    public function test_cached_index_does_not_queue_a_rebuild(): void
    {
        Bus::fake();
        Cache::put(CommunityIndexGate::FRESH_KEY, [['n' => 'Etobicoke', 'c' => 'Toronto', 't' => 12]], 120);

        $result = CommunityIndexGate::resolve();

        $this->assertSame('HIT', $result['source']);
        $this->assertSame('Etobicoke', $result['rows'][0]['n']);
        Bus::assertNotDispatched(RebuildCommunityIndexJob::class);
    }

    public function test_rebuild_logs_a_failure_and_keeps_the_last_copy(): void
    {
        Cache::put(CommunityIndexGate::STALE_KEY, [['n' => 'Barrie']], 300);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->level . ' ' . $event->message;
        });

        $rows = CommunityIndexGate::rebuild(function (): array {
            throw new RuntimeException('max_statement_time exceeded');
        });

        $web = CommunityIndexGate::resolve();

        $this->assertSame([['n' => 'Barrie']], $rows);
        $this->assertSame('COOLDOWN', $web['source']);
        $this->assertSame('Barrie', $web['rows'][0]['n']);
        $this->assertNull(Cache::get(CommunityIndexGate::FRESH_KEY));
        $this->assertNotSame([], array_values(array_filter(
            $logged,
            static fn (string $line): bool => str_contains($line, '[community-index] build failed')
        )));
    }

    public function test_empty_cache_returns_immediately_and_queues_one_job(): void
    {
        Bus::fake();
        $middleware = new CommunityIndexGuardMiddleware();
        $started = microtime(true);
        $responses = [];

        for ($i = 0; $i < 20; $i++) {
            $responses[] = $middleware->handle(
                Request::create('/api/v1/community-index', 'GET'),
                static fn () => response('built on the request', 500)
            );
        }

        $elapsed = microtime(true) - $started;

        $this->assertLessThan(1.0, $elapsed);
        foreach ($responses as $response) {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame([], json_decode($response->getContent(), true));
            $this->assertSame('EMPTY', $response->headers->get('X-Serik-Community-Index'));
            $this->assertStringContainsString('max-age=0', (string) $response->headers->get('Cache-Control'));
        }
        Bus::assertDispatchedTimes(RebuildCommunityIndexJob::class, 1);
    }

    public function test_unique_lock_blocks_a_second_job_and_a_failed_build_releases_it(): void
    {
        $job = new RebuildCommunityIndexJob();
        $lock = new UniqueLock(Cache::store());

        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, $job);
        $this->assertSame('serik-community-index', $job->uniqueId());
        $this->assertSame(180, $job->timeout);
        $this->assertSame(180, $job->uniqueFor);
        $this->assertLessThan(RebuildCommunityIndexJob::WORKER_TIMEOUT_SECONDS, $job->timeout);
        $this->assertLessThanOrEqual($job->timeout, $job->uniqueFor);
        $this->assertSame(90000, (int) config('serik.community_index.job_timeout_ms'));
        $this->assertLessThan($job->timeout * 1000, (int) config('serik.community_index.job_timeout_ms'));

        $this->assertTrue($lock->acquire($job));
        $this->assertFalse($lock->acquire($job));

        CommunityIndexGate::rebuild(function (): array {
            throw new RuntimeException('killed');
        });

        $this->assertTrue($lock->acquire($job));
        $lock->release($job);
        $this->assertNull(Cache::get(CommunityIndexGate::QUEUED_KEY));
    }

    public function test_warm_command_stores_the_index_the_high_worker_rebuilds(): void
    {
        app()->instance('serik.community-index.builder', static fn (): array => [
            ['n' => 'Oakville', 'c' => 'Oakville'],
        ]);

        $exit = Artisan::call('serik:community-index:warm');

        $this->assertSame(0, $exit);
        $this->assertTrue(CommunityIndexGate::hasFreshCopy());
        $this->assertSame(
            [['n' => 'Oakville', 'c' => 'Oakville']],
            Cache::get(CommunityIndexGate::FRESH_KEY)
        );
        $this->assertInstanceOf(
            WarmCommunityIndexCommand::class,
            Artisan::all()['serik:community-index:warm']
        );
        $this->assertSame('high', (new RebuildCommunityIndexJob())->queue);
    }

    public function test_json_null_community_names_are_excluded(): void
    {
        $rows = CommunityIndexGate::present([
            ['n' => 'null', 'c' => 'Kitchener', 't' => 2230],
            ['n' => 'NULL', 'c' => 'Toronto', 't' => 1],
            ['n' => 'Church-Yonge Corridor', 'c' => 'Toronto', 't' => 4],
        ]);

        $this->assertSame(['Church-Yonge Corridor'], array_column($rows, 'n'));
        $this->assertFalse(CommunityIndexGate::usableName('null'));
        $this->assertTrue(CommunityIndexGate::usableName('Waterfront Communities C1'));
    }

    public function test_middleware_returns_the_cached_index_without_calling_the_controller(): void
    {
        Cache::put(CommunityIndexGate::FRESH_KEY, [['n' => 'King']], 120);
        $middleware = new CommunityIndexGuardMiddleware();
        $request = Request::create('/api/v1/community-index', 'GET');
        $called = false;

        $response = $middleware->handle($request, function () use (&$called) {
            $called = true;

            return response('next', 500);
        });

        $this->assertFalse($called);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('HIT', $response->headers->get('X-Serik-Community-Index'));
        $this->assertSame([['n' => 'King']], json_decode($response->getContent(), true));
    }

    public function test_middleware_leaves_other_requests_alone(): void
    {
        $middleware = new CommunityIndexGuardMiddleware();
        $request = Request::create('/ontario/etobicoke-houses-for-sale', 'GET');
        $called = false;

        $response = $middleware->handle($request, function () use (&$called) {
            $called = true;

            return response('page', 200);
        });

        $this->assertTrue($called);
        $this->assertSame('page', $response->getContent());
    }
}
