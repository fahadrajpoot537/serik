<?php

use App\Http\Controllers\HealthController;
use App\Jobs\RunArtisanOnLowQueueJob;
use App\Support\SerikQueue;
use App\Support\SerikScheduler;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withCommands([
        \App\Console\Commands\SerikQueueStatusCommand::class,
        \App\Console\Commands\SerikQueueInstallImagesWorkerCommand::class,
        \App\Console\Commands\WarmHomepageCacheCommand::class,
        \App\Console\Commands\WarmCommunityIndexCommand::class,
        \App\Console\Commands\RestoreAdminAccessCommand::class,
        \App\Console\Commands\TrebArchiveImportCommand::class,
        \App\Console\Commands\TrebArchiveHealthCommand::class,
        \App\Console\Commands\ProcessGhlPendingMlsCommand::class,
        \App\Console\Commands\SerikQueueHealCommand::class,
        \App\Console\Commands\SerikQueuePruneDuplicatesCommand::class,
        \App\Console\Commands\SerikQueueRecoverFailedCommand::class,
        \App\Console\Commands\SerikReliabilityValidateCommand::class,
        \App\Console\Commands\SerikProductionOptimizeCommand::class,
        \App\Console\Commands\SerikRedisStatusCommand::class,
        \App\Console\Commands\SerikOctaneStartCommand::class,
    ])
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::get('/health/live', [HealthController::class, 'live'])->name('health.live');
            Route::get('/health/ready', [HealthController::class, 'ready'])->name('health.ready');
        },
    )
    ->withSchedule(function (Schedule $schedule): void {
        /*
        | Dual-priority queues — scheduler only DISPATCHES (<2s each).
        | HIGH worker: SyncLiveJob + GeocodePropertyJob + SyncPropertyHistoryJob
        | LOW worker:  GeocodeBacklogPropertyJob (+ optional maintenance)
        |
        | Do NOT schedule serik:geocode-all or queue:work here.
        | Task Scheduler: php artisan schedule:run every 1 minute.
        */

        $safe = function (string $command, array $arguments = []) {
            return function () use ($command, $arguments) {
                try {
                    @set_time_limit(30);
                    Artisan::call($command, $arguments);
                    $output = trim((string) Artisan::output());
                    if ($output !== '') {
                        echo $output . PHP_EOL;
                    }
                } catch (\Throwable $e) {
                    Log::error('[schedule-safe] ' . $command . ' failed: ' . $e->getMessage());
                } finally {
                    SerikScheduler::releaseDatabaseConnections();
                }

                return 0;
            };
        };

        $dispatchLow = function (string $command, array $arguments = [], bool $requireLightLoad = true) {
            return function () use ($command, $arguments, $requireLightLoad) {
                try {
                    if ($requireLightLoad && ! SerikScheduler::shouldDispatchHeavyLow()) {
                        Log::debug('[schedule] skipped heavy LOW dispatch', [
                            'command' => $command,
                            'low_depth' => SerikScheduler::lowQueueDepth(),
                        ]);

                        return 0;
                    }

                    RunArtisanOnLowQueueJob::dispatch($command, $arguments)
                        ->onQueue(SerikQueue::low());
                } catch (\Throwable $e) {
                    Log::error('[schedule] LOW dispatch failed: ' . $command . ' — ' . $e->getMessage());
                }

                return 0;
            };
        };

        // A) HIGH — live AMP import / geocode / history (worker does the work)
        $schedule->call($safe('serik:sync-live:dispatch', [
            '--days' => (int) config('serik.sync_live.days', 2),
            '--pages' => (int) config('serik.sync_live.pages', 2),
            '--max-seconds' => (int) config('serik.sync_live.max_seconds', 30),
            '--max-new' => (int) config('serik.sync_live.max_new', 15),
            '--page-size' => (int) config('serik.sync_live.page_size', 100),
        ]))
            ->name('serik-sync-live-dispatch')
            ->everyMinute()
            ->when(fn () => SerikScheduler::shouldRunStaggerSlot('serik-sync-live-dispatch'))
            ->withoutOverlapping(2)
            ->appendOutputTo(storage_path('logs/treb-sync-live.log'));

        // B) LOW — backlog geocode dispatcher (adaptive; pauses when HIGH is busy)
        $schedule->call($safe('serik:backlog:dispatch'))
            ->name('serik-backlog-dispatch')
            ->everyMinute()
            ->when(fn () => SerikScheduler::shouldRunStaggerSlot('serik-backlog-dispatch'))
            ->withoutOverlapping(2)
            ->appendOutputTo(storage_path('logs/treb-geocode-backlog.log'));

        // C) Stuck / failed recovery (lightweight SQL only)
        $schedule->call($safe('serik:geocode:reset-stuck'))
            ->name('serik-geocode-reset-stuck')
            ->everyFiveMinutes()
            ->withoutOverlapping(5)
            ->appendOutputTo(storage_path('logs/treb-geocode-backlog.log'));

        $schedule->call($safe('serik:geocode:retry-failed'))
            ->name('serik-geocode-retry-failed')
            ->hourly()
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/treb-geocode-backlog.log'));

        // D) Meili catch-up for recent actives — LOW queue only (never block schedule:run).
        $schedule->call($dispatchLow('serik:search-index-recent', [
            '--days' => 3,
            '--limit' => (int) config('serik.scheduler.search_index_recent_limit', 100),
        ]))
            ->name('serik-search-index-recent-dispatch')
            ->everyThirtyMinutes()
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/treb-search-index.log'));

        // Historical TREB import — LOW queue slices (was blocking schedule:run up to 4 min).
        if (config('serik.scheduler.import_historical_enabled', true)) {
            $schedule->call($dispatchLow('serik:import-historical', [
                '--resume' => true,
                '--max-runtime' => (int) config('serik.scheduler.import_historical_max_runtime', 120),
            ]))
                ->name('serik-import-historical-dispatch')
                ->hourly()
                ->withoutOverlapping(15)
                ->appendOutputTo(storage_path('logs/treb-historical.log'));
        }

        // E) Heavy maintenance → LOW queue (scheduler only dispatches)
        $schedule->call($dispatchLow('serik:catch-up', [
            '--from-year' => (int) config('serik.scheduler.catch_up_from_year', 2015),
            '--hours' => (float) config('serik.scheduler.catch_up_hours', 0.5),
            '--resume' => true,
            '--skip-existing' => true,
            '--no-geocode' => true,
        ]))
            ->name('serik-catch-up-dispatch')
            ->everyTwoHours()
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/treb-catch-up.log'));

        $schedule->call($dispatchLow('serik:import-amp-gaps', [
            '--resume' => true,
            '--page' => (int) config('serik.scheduler.amp_gaps_page', 50),
            '--max-runtime' => (int) config('serik.scheduler.amp_gaps_max_runtime', 60),
        ]))
            ->name('serik-amp-gaps-dispatch')
            ->hourly()
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/treb-amp-gaps.log'));

        $schedule->call($dispatchLow('serik:fix-slugs', [
            '--limit' => (int) config('serik.scheduler.fix_slugs_limit', 1000),
        ]))
            ->name('serik-fix-slugs-dispatch')
            ->hourly()
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/treb-fix-slugs.log'));

        $schedule->call($dispatchLow('serik:geocode-borrow', [
            '--limit' => (int) config('serik.scheduler.geocode_borrow_limit', 100),
            '--active-days' => 14,
            '--max-runtime' => 45,
        ]))
            ->name('serik-geocode-borrow-dispatch')
            ->dailyAt('01:45')
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/treb-geocode.log'));

        $schedule->call(function () use ($dispatchLow) {
            if (! SerikScheduler::shouldDispatchImageBackfill()) {
                Log::debug('[schedule] skipped image backfill (images queue depth)');

                return 0;
            }

            return $dispatchLow('serik:backfill-property-images', [
                '--limit' => (int) config('serik.scheduler.image_backfill_limit', 50),
            ], requireLightLoad: true)();
        })
            ->name('serik-backfill-property-images')
            ->everyFiveMinutes()
            ->withoutOverlapping(15)
            ->appendOutputTo(storage_path('logs/treb-images.log'));

        $schedule->call($dispatchLow('serik:sync-sold', [
            '--days' => 30,
            '--max-runtime' => 240,
        ]))
            ->name('serik-sync-sold-dispatch')
            ->hourly()
            ->withoutOverlapping(20)
            ->appendOutputTo(storage_path('logs/treb-sync-sold.log'));

        $schedule->call($dispatchLow('serik:sync-stale-status', [
            '--limit' => (int) config('serik.scheduler.stale_status_limit', 80),
        ]))
            ->name('serik-sync-stale-status-dispatch')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/treb-stale-status.log'));

        $schedule->call($dispatchLow('serik:reconcile', [
            '--days' => 7,
            '--fix-coords' => true,
        ]))
            ->name('serik-reconcile-dispatch')
            ->dailyAt('03:30')
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/treb-reconcile.log'));

        $schedule->call($dispatchLow('serik:sync-seo-navigation', [
            '--counts' => true,
            '--neighborhoods' => true,
        ]))
            ->name('serik-sync-seo-navigation-dispatch')
            ->dailyAt('04:15')
            ->withoutOverlapping(30)
            ->appendOutputTo(storage_path('logs/seo-navigation.log'));

        // Keep anonymous homepage HTML cache warm (MISS is ~10s+).
        // keys-only refreshes data/fragment keys; full HTML render only when cache cold.
        $schedule->call($dispatchLow('serik:cache:warm-homepage', array_filter([
            '--keys-only' => config('serik.scheduler.warm_homepage_keys_only', true) ? true : null,
        ]), requireLightLoad: false))
            ->name('serik-warm-homepage-dispatch')
            ->everyTenMinutes()
            ->withoutOverlapping(20)
            ->appendOutputTo(storage_path('logs/homepage-cache.log'));

        // Enterprise sold-history archive (AUTH2): scheduler ONLY dispatches.
        // Fan-out up to max_parallel_jobs; page leases prevent duplicate skips.
        // Worker: php artisan queue:work --queue=imports
        // Memurai lock + depth gate: imports never share workers with user-facing lanes.
        $schedule->call(function () {
            return \App\Support\SerikQueueLock::dispatchGuard('schedule-treb-archive-import', function () {
                try {
                    if (! config('treb.archive.enabled', true)) {
                        return 0;
                    }

                    if (! config('treb.auth2')) {
                        return 0;
                    }

                    if (! \App\Support\SerikScheduler::shouldDispatchImports()) {
                        Log::debug('[schedule] skipped imports fan-out (depth)');

                        return 0;
                    }

                    $maxParallel = max(1, (int) config('treb.archive.max_parallel_jobs', 4));
                    $pending = 0;
                    try {
                        $pending = (int) \Illuminate\Support\Facades\DB::table('jobs')
                            ->where('queue', \App\Support\SerikQueue::imports())
                            ->count();
                    } catch (\Throwable) {
                        $pending = 0;
                    }

                    $toDispatch = max(0, $maxParallel - $pending);
                    for ($i = 0; $i < $toDispatch; $i++) {
                        \App\Jobs\ProcessTrebArchiveImportJob::dispatch()
                            ->onQueue(\App\Support\SerikQueue::imports());
                    }
                } catch (\Throwable $e) {
                    Log::channel('treb_archive')->error(
                        '[schedule] ProcessTrebArchiveImportJob dispatch failed: ' . $e->getMessage()
                    );
                }

                return 0;
            }, 50) ?? 0;
        })
            ->name('serik-treb-archive-import-dispatch')
            ->everyMinute()
            ->when(fn () => SerikScheduler::shouldRunStaggerSlot('serik-treb-archive-import-dispatch'))
            ->withoutOverlapping(2)
            ->appendOutputTo(storage_path('logs/treb-archive-import.log'));

        // GoHighLevel MLS → Showings: claim pending tasks onto ghl queue.
        // Webhooks enqueue pending (+ sync job); this schedule is the safety net.
        // Worker: php artisan queue:work database --queue=ghl --sleep=1 --tries=8
        $ghlEvery = max(1, (int) config('gohighlevel.mls_sync.process_every_minutes', 1));
        $schedule->call($safe('serik:ghl:process-pending-mls', ['--dispatch' => true]))
            ->name('serik-ghl-process-pending-mls')
            ->cron('*/' . $ghlEvery . ' * * * *')
            ->withoutOverlapping(max(1, min(30, $ghlEvery)))
            ->appendOutputTo(storage_path('logs/ghl-mls-sync.log'));

        // Poll empty Showings (MLS set, address/price blank) and fill inline.
        // This is the reliable auto path when GHL workflow webhook is missing
        // or SerikQueueGhl is stopped.
        if (config('gohighlevel.mls_sync.poll_empty_showings', true)) {
            $pollEvery = max(1, (int) config('gohighlevel.mls_sync.poll_empty_every_minutes', 1));
            $pollLimit = max(1, (int) config('gohighlevel.mls_sync.poll_empty_limit', 50));
            $schedule->call(function () use ($pollLimit) {
                try {
                    @set_time_limit(180);
                    Artisan::call('serik:ghl:sync-all-showings', [
                        '--only-empty' => true,
                        '--sync' => true,
                        '--limit' => $pollLimit,
                    ]);
                    $output = trim((string) Artisan::output());
                    if ($output !== '') {
                        echo $output . PHP_EOL;
                    }
                } catch (\Throwable $e) {
                    Log::error('[schedule-safe] serik:ghl:sync-all-showings failed: ' . $e->getMessage());
                } finally {
                    SerikScheduler::releaseDatabaseConnections();
                }

                return 0;
            })
                ->name('serik-ghl-poll-empty-showings')
                ->cron('*/' . $pollEvery . ' * * * *')
                ->withoutOverlapping(max(2, min(10, $pollEvery * 2)))
                ->appendOutputTo(storage_path('logs/ghl-mls-sync.log'));
        }

        // Queue ecosystem self-heal — dispatch only (never heavy inline work).
        $schedule->call($safe('serik:queue:heal'))
            ->name('serik-queue-heal-dispatch')
            ->cron('*/' . max(1, (int) config('serik.orchestration.heal_every_minutes', 5)) . ' * * * *')
            ->withoutOverlapping(8)
            ->appendOutputTo(storage_path('logs/queue-heal.log'));
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\ForceCanonicalDomainMiddleware::class);
        $middleware->prepend(\App\Http\Middleware\BlockSensitivePathsMiddleware::class);
        $middleware->prepend(\App\Http\Middleware\WagesMaintenanceMiddleware::class);
        $middleware->prepend(\App\Http\Middleware\EarlyHomepageCacheMiddleware::class);
        // Must run BEFORE EarlyHomepageCache so blocked countries never get a cache HIT.
        $middleware->prepend(\App\Http\Middleware\GeoBlockMiddleware::class);
        // Outermost wrappers: security headers, then request ID (last prepend = first on the way in).
        $middleware->prepend(\App\Http\Middleware\SerikSecurityHeadersMiddleware::class);
        $middleware->prepend(\App\Http\Middleware\RequestCorrelationMiddleware::class);
        $middleware->prependToGroup('api', \App\Http\Middleware\SerikApiTimeBudgetMiddleware::class);
        // Last prepend runs first: answer community-index before the plugin controller.
        $middleware->prependToGroup('api', \App\Http\Middleware\CommunityIndexGuardMiddleware::class);
        \Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::except('/health/live');
        \Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::except('/health/ready');
        $middleware->appendToGroup('web', \App\Http\Middleware\CacheHomepageResponseMiddleware::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\RequestProfilerMiddleware::class);
        $middleware->prependToGroup('web', \App\Http\Middleware\UseRequestRootUrlInLocal::class);
        $middleware->prependToGroup('web', \App\Http\Middleware\DetectVisitorCityMiddleware::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\PropertyNoIndexHeaders::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\ApplyMortgageCalculatorFormContext::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\ApplyServiceInquiryFormContext::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->context(function (): array {
            $request = request();
            if (! $request) {
                return [];
            }

            return array_filter([
                'request_id' => $request->attributes->get('request_id') ?: $request->headers->get('X-Request-ID'),
                'method' => $request->method(),
                'path' => $request->path(),
            ]);
        });
    })
    ->create();

// Before any provider boots: if storage/logs is locked on IIS, use error_log
// so Log:: / report() never throw UnexpectedValueException on public pages.
$app->booting(function () use ($app): void {
    $helper = $app->basePath('app/helpers/image_alt.php');
    if (is_file($helper)) {
        require_once $helper;
    }

    $app->singleton(
        \Botble\Theme\Supports\SiteMapManager::class,
        \App\Support\SerikSiteMapManager::class
    );

    // Optional ops override when .env is not writable by IIS (see clear-serik-cache fix_logs).
    $logOverride = $app->basePath('bootstrap/cache/serik-log-channel.php');
    if (is_file($logOverride)) {
        $channel = include $logOverride;
        if (is_string($channel) && $channel !== '') {
            putenv('LOG_CHANNEL=' . $channel);
            $_ENV['LOG_CHANNEL'] = $channel;
            $_SERVER['LOG_CHANNEL'] = $channel;
        }
    }

    \App\Support\SerikLogging::ensureWritableOrFallback($app);
});

$app->booted(function () use ($app): void {
    $app->make('view')->prependNamespace(
        'packages/theme',
        resource_path('views/vendor/packages/theme')
    );

    $app->make('view')->composer('packages/theme::partials.header', function (): void {
        \App\Support\SerikSeo::apply();
    });

    add_filter('shortcode_should_skip_lazy_loading', static function (bool $skip, string $name, $compiled): bool {
        return $skip || \App\Support\SerikHomepage::shouldServerRenderShortcode($name, $compiled);
    }, 10, 3);

    add_filter('theme_preloader', static function (?string $html): ?string {
        if (\App\Support\SerikHomepage::isHomepageRequest()) {
            return null;
        }

        return $html;
    }, 1000);

    if (class_exists(\Botble\RealEstate\Models\Property::class) && ! defined('SERIK_PROPERTY_OBSERVER_REGISTERED')) {
        \Botble\RealEstate\Models\Property::observe(\App\Observers\PropertyHomepageCacheObserver::class);
        define('SERIK_PROPERTY_OBSERVER_REGISTERED', true);
    }
});

return $app;
