<?php

namespace Tests\Unit;

use App\Http\Middleware\CommunityIndexGuardMiddleware;
use App\Jobs\RebuildCommunityIndexJob;
use App\Support\CommunityIndexGate;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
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
