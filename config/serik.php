<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Dual-priority queue names (same database connection, separate workers)
    |--------------------------------------------------------------------------
    */
    'queues' => [
        'critical' => env('SERIK_QUEUE_CRITICAL', 'critical'),
        'high' => env('SERIK_QUEUE_HIGH', 'high'),
        'default' => env('SERIK_QUEUE_DEFAULT', 'default'),
        'images' => env('SERIK_QUEUE_IMAGES', 'images'),
        'imports' => env('SERIK_QUEUE_IMPORTS', 'imports'),
        'low' => env('SERIK_QUEUE_LOW', 'low'),
        // SearchBatchJob. The low worker listens to search-index, then low.
        // Default was `low`, so AMP warm closures shared that FIFO lane and
        // SearchBatchJob yielded behind them. search-index runs first.
        'search' => env('SERIK_QUEUE_SEARCH', 'search-index'),
        // Dedicated search-index lane (opt-in via SERIK_QUEUE_SEARCH=search-index).
        'search_index' => env('SERIK_QUEUE_SEARCH_INDEX', 'search-index'),
        'cache_refresh' => env('SERIK_QUEUE_CACHE_REFRESH', 'cache-refresh'),
        'ghl' => env('SERIK_QUEUE_GHL', 'ghl'),
        'notifications' => env('SERIK_QUEUE_NOTIFICATIONS', 'notifications'),
        'emails' => env('SERIK_QUEUE_EMAILS', 'emails'),
    ],

    /*
    | Property pages and /api/v1/property-census queue WarmPropertyCensusJob
    | on cache-refresh. Nothing consumes that queue unless SerikQueueCacheRefresh
    | is running, so this stays off. Census still warms via census:warm.
    | Turn on only after that worker is RUNNING.
    */
    'census_queue_warm' => filter_var(env('SERIK_CENSUS_QUEUE_WARM', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Queue orchestration (monitoring, self-heal, locks) — additive only
    |--------------------------------------------------------------------------
    */
    'orchestration' => [
        'enabled' => filter_var(env('SERIK_QUEUE_ORCHESTRATION', true), FILTER_VALIDATE_BOOLEAN),
        'stale_reserved_seconds' => (int) env('SERIK_QUEUE_STALE_RESERVED', 900),
        // RunArtisanOnLowQueueJob can intentionally run bounded maintenance longer
        // than the general stale reservation threshold.
        'maintenance_stale_reserved_seconds' => (int) env('SERIK_QUEUE_MAINTENANCE_STALE_RESERVED', 7500),
        'auto_requeue_failed' => filter_var(env('SERIK_QUEUE_AUTO_REQUEUE_FAILED', true), FILTER_VALIDATE_BOOLEAN),
        'failed_requeue_limit' => (int) env('SERIK_QUEUE_FAILED_REQUEUE_LIMIT', 25),
        'failed_requeue_max_age_hours' => (int) env('SERIK_QUEUE_FAILED_MAX_AGE_HOURS', 24),
        'failed_max_auto_retries' => (int) env('SERIK_QUEUE_FAILED_MAX_AUTO_RETRIES', 5),
        'failed_prune_hours' => (int) env('SERIK_QUEUE_FAILED_PRUNE_HOURS', 168),
        'retry_base_seconds' => (int) env('SERIK_QUEUE_RETRY_BASE', 60),
        'retry_max_seconds' => (int) env('SERIK_QUEUE_RETRY_MAX', 3600),
        // Opt-in: touch storage/framework/queue-restart.flag after deploy
        'auto_queue_restart' => filter_var(env('SERIK_QUEUE_AUTO_RESTART', true), FILTER_VALIDATE_BOOLEAN),
        'heal_every_minutes' => (int) env('SERIK_QUEUE_HEAL_EVERY', 5),
        // Prune duplicate queued jobs during self-heal (SyncLiveJob pile-up).
        'prune_duplicate_jobs' => filter_var(env('SERIK_QUEUE_PRUNE_DUPLICATES', true), FILTER_VALIDATE_BOOLEAN),
        'duplicate_job_rules' => [
            [
                'class' => \App\Jobs\SyncLiveJob::class,
                'queue' => env('SERIK_QUEUE_HIGH', 'high'),
                'keep' => 1,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Image persistence queue (TREB WebP / gallery)
    |--------------------------------------------------------------------------
    */
    'images' => [
        // Max PersistTrebImagesJob instances processing at once (all workers).
        'max_concurrent' => (int) env('SERIK_IMAGES_MAX_CONCURRENT', 2),
        // Pause backfill dispatch when pending images jobs reach this depth.
        'max_pending' => (int) env('SERIK_IMAGES_MAX_PENDING', 120),
        // Release job back to queue when no concurrency slot is free.
        'slot_wait_seconds' => (int) env('SERIK_IMAGES_SLOT_WAIT', 15),
        // Cooldown before the same property can be queued again (SSR/API dedupe).
        'dispatch_cooldown_seconds' => (int) env('SERIK_IMAGES_DISPATCH_COOLDOWN', 3600),
        // Throttle AMP/HTTP gallery fetches inside one job.
        'gallery_fetch_delay_ms' => (int) env('SERIK_IMAGES_GALLERY_DELAY_MS', 100),
    ],

    /*
    |--------------------------------------------------------------------------
    | Deferred Meilisearch sync (SearchBatchJob on LOW/search queue)
    |--------------------------------------------------------------------------
    */
    'search_sync' => [
        // Max properties indexed per Meilisearch addDocuments request (throughput only; same docs/order).
        'batch_size' => (int) env('SERIK_SEARCH_SYNC_BATCH', 50),
        // Bound one worker run so indexing cannot starve other LOW-lane work.
        'max_batches_per_job' => (int) env('SERIK_SEARCH_SYNC_MAX_BATCHES', 20),
        'max_seconds_per_job' => (int) env('SERIK_SEARCH_SYNC_MAX_SECONDS', 240),
        // Kept for config compatibility. SearchBatchYield no longer shrinks the
        // slice when low is busy: that cut the drain to one 50-row batch.
        'yield_to_other_low_jobs' => filter_var(env('SERIK_SEARCH_SYNC_YIELD', false), FILTER_VALIDATE_BOOLEAN),
        'busy_max_batches' => (int) env('SERIK_SEARCH_SYNC_BUSY_MAX_BATCHES', 20),
        'busy_max_seconds' => (int) env('SERIK_SEARCH_SYNC_BUSY_MAX_SECONDS', 240),
        'yield_delay_seconds' => (int) env('SERIK_SEARCH_SYNC_YIELD_DELAY', 0),
        // Requeue claimed-but-unfinished IDs after this many minutes (crash mid-index).
        'inflight_stale_minutes' => (int) env('SERIK_SEARCH_INFLIGHT_STALE', 30),
        // Retain a dispatch guard while a batch worker owns the backlog.
        'dispatch_guard_seconds' => (int) env('SERIK_SEARCH_SYNC_DISPATCH_GUARD', 360),
        // Persistent Meilisearch failures retain the durable pending checkpoint and cool down
        // before queue self-healing attempts another batch worker.
        'failure_backoff_base_seconds' => (int) env('SERIK_SEARCH_SYNC_FAILURE_BACKOFF_BASE', 30),
        'failure_backoff_max_seconds' => (int) env('SERIK_SEARCH_SYNC_FAILURE_BACKOFF_MAX', 900),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reliability / integrity (additive)
    |--------------------------------------------------------------------------
    */
    'reliability' => [
        'ghl_stuck_minutes' => (int) env('SERIK_GHL_STUCK_MINUTES', 45),
    ],

    /*
    |--------------------------------------------------------------------------
    | Live sync (HIGH lane)
    |--------------------------------------------------------------------------
    */
    'sync_live' => [
        'days' => (int) env('SERIK_SYNC_LIVE_DAYS', 2),
        'pages' => (int) env('SERIK_SYNC_LIVE_PAGES', 2),
        'max_seconds' => (int) env('SERIK_SYNC_LIVE_MAX_SECONDS', 30),
        'max_new' => (int) env('SERIK_SYNC_LIVE_MAX_NEW', 15),
        'page_size' => (int) env('SERIK_SYNC_LIVE_PAGE_SIZE', 100),
        // Inline Nominatim during SyncLiveJob blocks HIGH; prefer async chain only.
        'inline_geocode' => filter_var(env('SERIK_SYNC_LIVE_INLINE_GEOCODE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backlog dispatcher (LOW lane)
    |--------------------------------------------------------------------------
    */
    'backlog' => [
        // Max GeocodeBacklogPropertyJob dispatches per scheduler tick.
        'dispatch_limit' => (int) env('SERIK_BACKLOG_DISPATCH', 20),
        // If HIGH queue has this many waiting jobs, pause / shrink backlog.
        'high_depth_pause' => (int) env('SERIK_BACKLOG_PAUSE_HIGH_DEPTH', 5),
        'active_only' => filter_var(env('SERIK_BACKLOG_ACTIVE_ONLY', true), FILTER_VALIDATE_BOOL),
        'days' => (int) env('SERIK_BACKLOG_DAYS', 90),
        // Extra sleep (ms) between LOW geocodes when HIGH has pending work.
        'throttle_ms_when_busy' => (int) env('SERIK_BACKLOG_THROTTLE_MS', 500),
    ],

    'geocode' => [
        // Reset processing → pending if started older than this.
        'stuck_minutes' => (int) env('SERIK_GEOCODE_STUCK_MINUTES', 20),
        // Max rows reset / requeued per dispatcher tick.
        'reset_limit' => (int) env('SERIK_GEOCODE_RESET_LIMIT', 100),
        'retry_failed_limit' => (int) env('SERIK_GEOCODE_RETRY_FAILED_LIMIT', 80),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduler — keep schedule:run under ~2s on production IIS
    |--------------------------------------------------------------------------
    | Heavy commands must dispatch to LOW queue workers, never Artisan::call()
    | inside schedule:run (blocks Task Scheduler + competes with web traffic).
    */
    'scheduler' => [
        // Skip new LOW maintenance dispatches when queue depth is at/above this.
        'max_low_queue_depth' => (int) env('SERIK_SCHEDULER_MAX_LOW_DEPTH', 3),
        // Cap imports fan-out when the imports lane is already deep (never touches high/low).
        'max_imports_queue_depth' => (int) env('SERIK_SCHEDULER_MAX_IMPORTS_DEPTH', 12),
        // Do not dispatch another SyncLiveJob while this many are already pending on HIGH.
        'max_sync_live_pending' => (int) env('SERIK_SCHEDULER_MAX_SYNC_LIVE_PENDING', 1),
        // 1 = all every-minute tasks run each minute (default). 2 = stagger even/odd minutes.
        'stagger_slots' => (int) env('SERIK_SCHEDULER_STAGGER_SLOTS', 2),
        'search_index_recent_limit' => (int) env('SERIK_SEARCH_INDEX_RECENT_LIMIT', 100),
        'import_historical_enabled' => filter_var(env('SERIK_IMPORT_HISTORICAL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'import_historical_max_runtime' => (int) env('SERIK_IMPORT_HISTORICAL_MAX_RUNTIME', 120),
        'treb_images_max_runtime' => (int) env('SERIK_TREB_IMAGES_MAX_RUNTIME', 600),
        'treb_images_chunk' => (int) env('SERIK_TREB_IMAGES_CHUNK', 50),
        // Catch-up / AMP gaps — keep LOW worker slices short.
        'catch_up_hours' => (float) env('SERIK_CATCH_UP_HOURS', 0.5),
        'catch_up_from_year' => (int) env('SERIK_CATCH_UP_FROM_YEAR', 2015),
        'amp_gaps_page' => (int) env('SERIK_AMP_GAPS_PAGE', 50),
        'amp_gaps_max_runtime' => (int) env('SERIK_AMP_GAPS_MAX_RUNTIME', 60),
        'fix_slugs_limit' => (int) env('SERIK_FIX_SLUGS_LIMIT', 1000),
        'geocode_borrow_limit' => (int) env('SERIK_GEOCODE_BORROW_LIMIT', 100),
        'image_backfill_limit' => (int) env('SERIK_IMAGE_BACKFILL_LIMIT', 50),
        'stale_status_limit' => (int) env('SERIK_STALE_STATUS_LIMIT', 80),
        // Homepage warm: keys-only skips full HTTP render when HTML cache is fresh.
        'warm_homepage_keys_only' => filter_var(env('SERIK_WARM_HOMEPAGE_KEYS_ONLY', true), FILTER_VALIDATE_BOOLEAN),
        // Platform schedules these. Default off so a 1-minute task cannot delete
        // accounts, audit rows, duplicate listings, or out-of-Ontario coordinates.
        'purge_expired_accounts' => filter_var(env('SERIK_SCHEDULE_PURGE_EXPIRED_ACCOUNTS', false), FILTER_VALIDATE_BOOLEAN),
        'prune_audit_history' => filter_var(env('SERIK_SCHEDULE_PRUNE_AUDIT_HISTORY', false), FILTER_VALIDATE_BOOLEAN),
        'reconcile_delete_duplicates' => filter_var(env('SERIK_RECONCILE_DELETE_DUPLICATES', false), FILTER_VALIDATE_BOOLEAN),
        'reconcile_reset_coordinates' => filter_var(env('SERIK_RECONCILE_RESET_COORDINATES', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Public property search (smart-search / browse helpers)
    |--------------------------------------------------------------------------
    */
    'search' => [
        // MLS ListingKey path: query MySQL unique external_id BEFORE Meilisearch.
        // Meili often misses (index lag vs re_properties); waiting on Meili first made
        // exact MLS lookups slow. Set SERIK_SEARCH_MLS_MYSQL_FIRST=false to restore
        // the previous Meili → MySQL → AMP order.
        'mls_mysql_first' => filter_var(env('SERIK_SEARCH_MLS_MYSQL_FIRST', true), FILTER_VALIDATE_BOOLEAN),
        // Exact MLS miss → live AMP only when digit count is high enough (full keys).
        // Typing C12896… must not pay a multi-second AMP round-trip per keystroke.
        'mls_amp_min_digits' => max(5, (int) env('SERIK_SEARCH_MLS_AMP_MIN_DIGITS', 7)),
        // Cache empty exact MLS misses so retries do not re-hit AMP.
        'mls_empty_cache_seconds' => max(5, (int) env('SERIK_SEARCH_MLS_EMPTY_CACHE_SECONDS', 45)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Live AMP sync (SyncLiveJob → importRecentModifiedAmpListings)
    |--------------------------------------------------------------------------
    | batched_upsert defaults FALSE so production keeps Eloquent firstOrNew/save
    | until explicitly enabled after staging verification.
    */
    'sync' => [
        'batched_upsert' => filter_var(env('SERIK_SYNC_BATCHED_UPSERT', false), FILTER_VALIDATE_BOOLEAN),
        'upsert_chunk' => (int) env('SERIK_SYNC_UPSERT_CHUNK', 100),
    ],

    /*
    |--------------------------------------------------------------------------
    | Geo block (public site)
    |--------------------------------------------------------------------------
    | When enabled, only listed ISO country codes may view the public site.
    | Admin + API + ajax shortcode routes are bypassed (see middleware).
    */
    'geo_block' => [
        'enabled' => filter_var(env('GEO_BLOCK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'allowed_countries' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('GEO_BLOCK_ALLOWED_COUNTRIES', 'US,CA,PK'))
        ))),
        'bypass_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('GEO_BLOCK_BYPASS_IPS', ''))
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Request profiling (disabled by default)
    |--------------------------------------------------------------------------
    */
    'profile_requests' => filter_var(env('SERIK_PROFILE_REQUESTS', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | HTTP time budgets (explicit limits — avoids silent max_execution fatals)
    |--------------------------------------------------------------------------
    */
    'http' => [
        'api_default_max_seconds' => (int) env('SERIK_HTTP_API_MAX_SECONDS', 55),
        'map_bundle_max_seconds' => (int) env('SERIK_HTTP_MAP_BUNDLE_MAX_SECONDS', 45),
        'geocode_community_max_seconds' => (int) env('SERIK_HTTP_GEOCODE_COMMUNITY_MAX_SECONDS', 35),
        'api_route_max_seconds' => [
            'api/v1/map-property-bundle/*' => (int) env('SERIK_HTTP_MAP_BUNDLE_MAX_SECONDS', 45),
            'api/v1/geocode-community' => (int) env('SERIK_HTTP_GEOCODE_COMMUNITY_MAX_SECONDS', 35),
            // First census hit may need ADA/CSD SDMX chunks (~50–80s); cached after that.
            'api/v1/property-census/*' => (int) env('SERIK_HTTP_PROPERTY_CENSUS_MAX_SECONDS', 150),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Community index (/api/v1/community-index)
    |--------------------------------------------------------------------------
    | The web request serves the last good copy. RebuildCommunityIndexJob runs
    | on the high worker with a longer statement limit. The 5-minute scheduler
    | is not used. Rollback: SERIK_COMMUNITY_INDEX_GUARD=false
    */
    'community_index' => [
        'guard' => filter_var(env('SERIK_COMMUNITY_INDEX_GUARD', true), FILTER_VALIDATE_BOOLEAN),
        'timeout_ms' => (int) env('SERIK_COMMUNITY_INDEX_TIMEOUT_MS', 20000),
        'job_timeout' => (int) env('SERIK_COMMUNITY_INDEX_JOB_TIMEOUT', 180),
        'job_timeout_ms' => (int) env('SERIK_COMMUNITY_INDEX_JOB_TIMEOUT_MS', 90000),
        'lock_seconds' => (int) env('SERIK_COMMUNITY_INDEX_LOCK_SECONDS', 12),
        'wait_seconds' => (int) env('SERIK_COMMUNITY_INDEX_WAIT_SECONDS', 0),
        'ttl' => (int) env('SERIK_COMMUNITY_INDEX_TTL', 21600),
        'stale_ttl' => (int) env('SERIK_COMMUNITY_INDEX_STALE_TTL', 604800),
        'failure_ttl' => (int) env('SERIK_COMMUNITY_INDEX_FAILURE_TTL', 30),
        'require_statement_timeout' => filter_var(env('SERIK_COMMUNITY_INDEX_REQUIRE_TIMEOUT', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    | Ontario landing HTML. A stale page is returned immediately and refreshed
    | on the low queue. Rollback: SERIK_ONTARIO_SERVE_STALE=false
    */
    'ontario_serve_stale' => filter_var(env('SERIK_ONTARIO_SERVE_STALE', true), FILTER_VALIDATE_BOOLEAN),

    /*
    | Maximum pins in /api/v1/map-properties at any zoom. Default 2500.
    | Rollback / raise: SERIK_MAP_FEATURE_CAP
    */
    'map_feature_cap' => (int) env('SERIK_MAP_FEATURE_CAP', 2500),

    /*
    | Etobicoke uses Meili only while its total is at least this fraction of
    | the MySQL district count. Below that, or when Meili is down, SQL is used.
    | Default 0.95.
    */
    'district_meili_min_ratio' => (float) env('SERIK_DISTRICT_MEILI_MIN_RATIO', 0.95),

    /*
    |--------------------------------------------------------------------------
    | Response / payload cache TTLs (seconds)
    |--------------------------------------------------------------------------
    */
    'cache' => [
        'property_detail_ttl' => (int) env('SERIK_PROPERTY_DETAIL_TTL', 1800),
        'homepage_ttl' => (int) env('SERIK_HOMEPAGE_TTL', 10800),
        'fragment_ttl' => (int) env('SERIK_FRAGMENT_TTL', 7200),
        'featured_ttl' => (int) env('SERIK_FEATURED_TTL', 1200),
        'counts_ttl' => (int) env('SERIK_COUNTS_TTL', 3600),
        'place_search_ttl' => (int) env('SERIK_PLACE_SEARCH_TTL', 86400),
        'related_ttl' => (int) env('SERIK_RELATED_TTL', 900),
        // After homepage warm, also warm map APIs + popular place searches (guest only).
        'warm_extended_on_homepage' => filter_var(env('SERIK_CACHE_WARM_EXTENDED', false), FILTER_VALIDATE_BOOLEAN),
        // Full warm (serik:cache:warm) — used by deploy / cache-refresh worker.
        'warm_dispatch_on_optimize' => filter_var(env('SERIK_CACHE_WARM_ON_OPTIMIZE', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Production security headers (additive — does not change page content)
    |--------------------------------------------------------------------------
    */
    'security' => [
        'headers_enabled' => filter_var(env('SERIK_SECURITY_HEADERS', true), FILTER_VALIDATE_BOOLEAN),
        'hsts_enabled' => filter_var(env('SERIK_HSTS', true), FILTER_VALIDATE_BOOLEAN),
        'hsts_max_age' => (int) env('SERIK_HSTS_MAX_AGE', 31536000),
        'hsts_preload' => filter_var(env('SERIK_HSTS_PRELOAD', false), FILTER_VALIDATE_BOOLEAN),
        // Permissive CSP: allows existing Maps / GHL / CDN / inline theme scripts.
        'csp_enabled' => filter_var(env('SERIK_CSP', true), FILTER_VALIDATE_BOOLEAN),
        'csp_report_only' => filter_var(env('SERIK_CSP_REPORT_ONLY', false), FILTER_VALIDATE_BOOLEAN),
        // MapLibre (and similar map engines) spawn Web Workers from blob: URLs.
        // Without an explicit worker-src, browsers fall back to script-src, which
        // historically omitted blob: and silently blocked clustering / pin layers.
        'csp' => env(
            'SERIK_CSP_POLICY',
            "default-src 'self' https: data: blob:; "
            . "script-src 'self' 'unsafe-inline' 'unsafe-eval' https: blob:; "
            . "worker-src 'self' blob: https:; "
            . "child-src 'self' blob: https:; "
            . "style-src 'self' 'unsafe-inline' https:; "
            . "img-src 'self' data: blob: https:; "
            . "font-src 'self' data: https:; "
            . "connect-src 'self' https: wss: ws:; "
            . "frame-src 'self' https:; "
            . "media-src 'self' https: data: blob:; "
            . "object-src 'none'; "
            . "base-uri 'self'; "
            . "form-action 'self' https:; "
            . "frame-ancestors 'self'; "
            . 'upgrade-insecure-requests'
        ),
        'permissions_policy' => env(
            'SERIK_PERMISSIONS_POLICY',
            'accelerometer=(), camera=(), geolocation=(self), gyroscope=(), magnetometer=(), microphone=(), payment=(), usb=()'
        ),
        'corp' => env('SERIK_CORP', 'same-site'),
        'coop' => env('SERIK_COOP', 'same-origin-allow-popups'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Appointment scheduler (consultation calendar)
    |--------------------------------------------------------------------------
    |
    | Displayed times remain Eastern Time. Availability is evaluated in this
    | timezone so DST is handled correctly. Do not use UTC for "today".
    |
    */
    'appointment' => [
        'timezone' => env('SERIK_APPOINTMENT_TIMEZONE', 'America/Toronto'),
        'max_year' => (int) env('SERIK_APPOINTMENT_MAX_YEAR', 2030),
        'inquiry_type_field_id' => env('GOHIGHLEVEL_APPOINTMENT_INQUIRY_TYPE_FIELD_ID', ''),
        'source' => env('SERIK_APPOINTMENT_SOURCE', 'Serik.ca - Appointment'),
        'calendar_id' => env('GOHIGHLEVEL_APPOINTMENT_CALENDAR_ID', ''),
        'calendar_api_version' => env('GOHIGHLEVEL_APPOINTMENT_CALENDAR_API_VERSION', '2021-04-15'),
        'assigned_user_id' => env('GOHIGHLEVEL_APPOINTMENT_ASSIGNED_USER_ID', ''),
        'notify_email' => env('SERIK_APPOINTMENT_NOTIFY_EMAIL', ''),
        'date_field_id' => env('GOHIGHLEVEL_APPOINTMENT_DATE_FIELD_ID', ''),
        'time_field_id' => env('GOHIGHLEVEL_APPOINTMENT_TIME_FIELD_ID', ''),
        'timezone_field_id' => env('GOHIGHLEVEL_APPOINTMENT_TIMEZONE_FIELD_ID', ''),
        'booking_ref_field_id' => env('GOHIGHLEVEL_APPOINTMENT_BOOKING_REF_FIELD_ID', ''),
        'submitted_page_field_id' => env('GOHIGHLEVEL_APPOINTMENT_SUBMITTED_PAGE_FIELD_ID', ''),
        'assigned_member_field_id' => env('GOHIGHLEVEL_APPOINTMENT_ASSIGNED_MEMBER_FIELD_ID', ''),
        'property_url_field_id' => env('GOHIGHLEVEL_APPOINTMENT_PROPERTY_URL_FIELD_ID', ''),
        'slot_minutes' => (int) env('SERIK_APPOINTMENT_SLOT_MINUTES', 30),
        'process_sync' => filter_var(env('SERIK_APPOINTMENT_PROCESS_SYNC', true), FILTER_VALIDATE_BOOLEAN),
        'job_tries' => (int) env('SERIK_APPOINTMENT_JOB_TRIES', 8),
        'job_timeout' => (int) env('SERIK_APPOINTMENT_JOB_TIMEOUT', 180),
        'job_backoff' => [15, 30, 60, 120, 300, 600, 900],
    ],

    'phone' => [
        'default_region' => env('SERIK_PHONE_DEFAULT_REGION', 'CA'),
        'default_country_calling_code' => env('SERIK_PHONE_DEFAULT_COUNTRY_CODE', '1'),
        'office_display' => env('SERIK_OFFICE_PHONE_DISPLAY', '+1 (647) 578-9400'),
        'office_e164' => env('SERIK_OFFICE_PHONE_E164', '+16475789400'),
    ],

    'office' => [
        // Official address is read from the footer Site Information widget when empty.
        'address' => env('SERIK_OFFICE_ADDRESS', ''),
        // Optional verified Google Maps place URL. When empty, a search URL is built from the official address.
        'maps_place_url' => env('SERIK_OFFICE_MAPS_URL', ''),
    ],

    'location' => [
        'mock_city' => env('SERIK_LOCATION_MOCK_CITY'),
        'mock_lat' => env('SERIK_LOCATION_MOCK_LAT'),
        'mock_lng' => env('SERIK_LOCATION_MOCK_LNG'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Health endpoints (/health/live, /health/ready)
    |--------------------------------------------------------------------------
    */
    'health' => [
        'token' => env('SERIK_HEALTH_TOKEN', ''),
        'meilisearch_timeout' => (float) env('SERIK_HEALTH_MEILI_TIMEOUT', 1.0),
        'redis_timeout' => (float) env('SERIK_HEALTH_REDIS_TIMEOUT', 1.5),
        'db_timeout' => (float) env('SERIK_HEALTH_DB_TIMEOUT', 2.0),
        /*
         | Meilisearch heal (serik:queue:heal). Defaults preserve prior behavior
         | except for clearer logging + NSSM service restart when installed.
         | Auto-spawning meilisearch.exe is opt-in (local XAMPP without NSSM).
         */
        'meili_heal' => [
            'enabled' => filter_var(env('SERIK_MEILI_HEAL', true), FILTER_VALIDATE_BOOLEAN),
            'service_name' => env('SERIK_MEILI_SERVICE', 'SerikMeilisearch'),
            'auto_start_process' => filter_var(env('SERIK_MEILI_AUTO_START', false), FILTER_VALIDATE_BOOLEAN),
            'start_command' => env('SERIK_MEILI_START_CMD', ''),
            'down_log_seconds' => (int) env('SERIK_MEILI_DOWN_LOG_SECONDS', 120),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Request correlation (X-Request-ID)
    |--------------------------------------------------------------------------
    */
    'request_id' => [
        'log_success' => filter_var(env('SERIK_REQUEST_LOG_SUCCESS', false), FILTER_VALIDATE_BOOLEAN),
        'slow_ms' => (int) env('SERIK_REQUEST_SLOW_MS', 2000),
    ],

];
