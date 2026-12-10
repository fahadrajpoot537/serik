<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class OntarioSeoPageCache
{
    public const TTL = 1800;

    public const STALE_TTL = 86400;

    public const VERSION = 'v23';

    /**
     * @return array<int, string>
     */
    public static function allowedQueryKeys(): array
    {
        return [
            'open_house', 'status', 'community', 'home_types', 'subtypes', 'page', 'bedroom', 'k',
            'type', 'per_page', 'min_price', 'max_price', 'bathroom', 'min_square', 'sort_by',
            'location',
        ];
    }

    public static function key(Request $request, string $seo, string $authPart = ':anon'): ?string
    {
        if (! $request->isMethod('GET') || $request->ajax() || $request->wantsJson()) {
            return null;
        }

        foreach ($request->query() as $key => $value) {
            if (! in_array($key, self::allowedQueryKeys(), true)) {
                return null;
            }
        }

        return 'ontario_seo_html_' . self::VERSION . $authPart . ':' . md5(strtolower($seo) . '|' . $request->getQueryString());
    }

    public static function get(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        $cached = Cache::get($key);

        if (! is_string($cached) || $cached === '') {
            return null;
        }

        $request = request();
        if ($request instanceof Request) {
            $cached = HomepageResponseCache::alignLoopbackOrigins($cached, $request);
        }

        return $cached;
    }

    public static function getStale(?string $key): ?string
    {
        if ($key === null || $key === '' || ! self::serveStale()) {
            return null;
        }

        $cached = Cache::get(self::staleKey($key));

        if (! is_string($cached) || $cached === '') {
            return null;
        }

        $request = request();
        if ($request instanceof Request) {
            $cached = HomepageResponseCache::alignLoopbackOrigins($cached, $request);
        }

        return $cached;
    }

    public static function put(string $key, string $html): void
    {
        if ($html === '' || str_contains($html, 'No properties found.')) {
            return;
        }

        Cache::put($key, $html, self::TTL);
        Cache::put(self::staleKey($key), $html, self::STALE_TTL);
    }

    /**
     * One rebuild per key. The visitor is not the process that renders it.
     */
    public static function queueRefresh(Request $request, string $seo): void
    {
        if (! self::serveStale()) {
            return;
        }

        $key = self::key($request, $seo, ':anon');
        if ($key === null) {
            return;
        }

        if (! Cache::add('ontario_rebuild:' . $key, 1, 120)) {
            return;
        }

        \App\Jobs\RebuildOntarioSeoPageJob::dispatch($seo, (string) $request->getQueryString())
            ->onQueue(\App\Support\SerikQueue::low());
    }

    public static function serveStale(): bool
    {
        return (bool) config('serik.ontario_serve_stale', true);
    }

    public static function staleKey(string $key): string
    {
        return $key . ':stale';
    }
}
