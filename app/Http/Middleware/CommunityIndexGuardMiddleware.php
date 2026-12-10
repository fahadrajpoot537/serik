<?php

namespace App\Http\Middleware;

use App\Support\CommunityIndexGate;
use Botble\RealEstate\Services\PropertySearchService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves /api/v1/community-index from a single-flight cache.
 * Rollback: SERIK_COMMUNITY_INDEX_GUARD=false
 */
class CommunityIndexGuardMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') || $request->path() !== 'api/v1/community-index' || ! CommunityIndexGate::enabled()) {
            return $next($request);
        }

        $result = CommunityIndexGate::resolve(function () {
            $index = app(PropertySearchService::class)->getPublicCommunityIndex();

            return is_array($index) ? $index : [];
        });

        return response()
            ->json($result['rows'])
            ->header('Cache-Control', $this->cacheControl($result))
            ->header('X-Serik-Community-Index', $result['source']);
    }

    /**
     * @param  array{rows: array<int, mixed>, source: string}  $result
     */
    private function cacheControl(array $result): string
    {
        if ($result['rows'] !== [] || $result['source'] === 'HIT' || $result['source'] === 'MISS') {
            return 'public, max-age=3600, stale-while-revalidate=86400';
        }

        return 'public, max-age=30';
    }
}
