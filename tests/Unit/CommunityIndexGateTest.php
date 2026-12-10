<?php

namespace Tests\Unit;

use App\Http\Middleware\CommunityIndexGuardMiddleware;
use App\Support\CommunityIndexGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        ]);
        Cache::flush();
    }

    public function test_cold_build_runs_once_then_cache_hit(): void
    {
        $calls = 0;
        $builder = function () use (&$calls): array {
            $calls++;

            return [['n' => 'Etobicoke', 'c' => 'Toronto', 't' => 12]];
        };

        $first = CommunityIndexGate::resolve($builder);
        $second = CommunityIndexGate::resolve($builder);

        $this->assertSame(1, $calls);
        $this->assertSame('MISS', $first['source']);
        $this->assertSame('HIT', $second['source']);
        $this->assertSame('Etobicoke', $second['rows'][0]['n']);
    }

    public function test_waiter_does_not_run_the_query_while_the_lock_is_held(): void
    {
        Cache::put(CommunityIndexGate::STALE_KEY, [['n' => 'Mississauga']], 300);
        $lock = Cache::lock(CommunityIndexGate::LOCK_KEY, 30);
        $this->assertTrue($lock->get());

        try {
            $calls = 0;
            $result = CommunityIndexGate::resolve(function () use (&$calls): array {
                $calls++;

                return [['n' => 'built']];
            });
        } finally {
            $lock->release();
        }

        $this->assertSame(0, $calls);
        $this->assertSame('BUSY', $result['source']);
        $this->assertSame('Mississauga', $result['rows'][0]['n']);
        $this->assertNull(Cache::get(CommunityIndexGate::FRESH_KEY));
    }

    public function test_failed_build_serves_stale_and_does_not_retry_during_cooldown(): void
    {
        Cache::put(CommunityIndexGate::STALE_KEY, [['n' => 'Barrie']], 300);
        $calls = 0;
        $builder = function () use (&$calls): array {
            $calls++;
            throw new RuntimeException('max_statement_time exceeded');
        };

        $failed = CommunityIndexGate::resolve($builder);
        $again = CommunityIndexGate::resolve($builder);

        $this->assertSame(1, $calls);
        $this->assertSame('ERROR', $failed['source']);
        $this->assertSame('COOLDOWN', $again['source']);
        $this->assertSame('Barrie', $failed['rows'][0]['n']);
        $this->assertSame('Barrie', $again['rows'][0]['n']);
        $this->assertNull(Cache::get(CommunityIndexGate::FRESH_KEY));
    }

    public function test_cold_build_is_skipped_when_the_statement_timeout_cannot_be_set(): void
    {
        config(['serik.community_index.require_statement_timeout' => true]);
        DB::shouldReceive('statement')->atLeast()->once()->andThrow(new RuntimeException('unknown system variable'));
        DB::shouldReceive('selectOne')->never();

        $calls = 0;
        $result = CommunityIndexGate::resolve(function () use (&$calls): array {
            $calls++;

            return [['n' => 'nope']];
        });

        $this->assertSame(0, $calls);
        $this->assertSame([], $result['rows']);
        $this->assertSame('SKIPPED', $result['source']);
        $this->assertNull(Cache::get(CommunityIndexGate::FRESH_KEY));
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
