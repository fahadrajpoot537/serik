<?php

namespace App\Http\Controllers;

use App\Support\TrebImageDerivative;
use App\Support\TrebImageProxy;
use Botble\RealEstate\Models\Property;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams TREB CDN images through same-origin URLs (trreb-image.ampre.ca blocks browsers).
 */
final class TrebWebpController extends Controller
{
    public function __invoke(Request $request, string $listingKey, string $filename): Response
    {
        if (! preg_match('/^(cover|\d{2})\.webp$/i', $filename)) {
            abort(404);
        }

        $listingKey = strtoupper(trim($listingKey));
        // Header typeahead asks for a file already on disk. A remote AMP fetch
        // here holds the only PHP worker and the next search never gets through.
        $localOnly = $request->query('local') === '1';

        if (! $localOnly) {
            // Same-origin proxy is allowed to call AMP (see shouldSkipRemoteAmpFetch).
            app()->instance('serik.live_treb_fallback', true);
        }

        $property = $localOnly
            ? null
            : Property::query()
                ->where('external_id', $listingKey)
                ->first(['image_val', 'external_id']);

        $w = $request->query('w');
        $maxWidth = is_numeric($w) ? TrebImageDerivative::normalizeWidth((int) $w) : null;

        return TrebImageProxy::stream(
            $listingKey,
            $filename,
            $property?->image_val,
            $maxWidth,
            ! $localOnly
        );
    }
}
