<?php

namespace App\Support;

use Botble\RealEstate\Models\Property;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Theme\homzen\Supports\TrebPropertyHelper;

/**
 * Browser-safe TREB image URLs. trreb-image.ampre.ca returns 403 in browsers,
 * so the frontend uses same-origin proxy paths that stream from CDN on demand.
 * No WebP conversion, disk storage, or queue processing.
 */
final class TrebImageProxy
{
    private const HTTP_TIMEOUT = 20;

    public static function coverPublicUrl(string $listingKey): string
    {
        $listingKey = strtoupper(preg_replace('/[^A-Z0-9]/', '', $listingKey));
        if ($listingKey === '') {
            return SerikMediaUrl::placeholder();
        }

        self::discardUnusablePublicFile($listingKey, 'cover.webp');

        if (self::savedPublicFile($listingKey, 'cover.webp') !== null) {
            return self::publicUrl($listingKey, 0);
        }

        $fallbackIndex = self::firstUsableGalleryIndex($listingKey);
        if ($fallbackIndex !== null) {
            return self::publicUrl($listingKey, $fallbackIndex);
        }

        return self::publicUrl($listingKey, 0);
    }

    public static function publicUrl(string $listingKey, int $index = 0): string
    {
        $listingKey = strtoupper(preg_replace('/[^A-Z0-9]/', '', $listingKey));
        if ($listingKey === '') {
            return SerikMediaUrl::placeholder();
        }

        $filename = $index === 0 ? 'cover.webp' : sprintf('%02d.webp', $index);
        self::discardUnusablePublicFile($listingKey, $filename);

        return CanonicalUrl::normalize(asset('storage/properties/treb/' . $listingKey . '/' . $filename));
    }

    public static function filenameToIndex(string $filename): ?int
    {
        $filename = strtolower(trim($filename));
        if ($filename === 'cover.webp') {
            return 0;
        }

        if (preg_match('/^(\d{2})\.webp$/', $filename, $matches)) {
            return max(0, (int) $matches[1]);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function remoteUrlsForListing(string $listingKey, ?string $imageVal = null): array
    {
        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '') {
            return [];
        }

        $urls = TrebPropertyHelper::getPropertyImagesForPersistence($listingKey, $imageVal);

        return TrebMediaFilter::filterPhotoUrls(array_values(array_filter($urls, static fn ($url): bool => is_string($url) && trim($url) !== '')));
    }

    public static function remoteUrlAtIndex(string $listingKey, int $index, ?string $imageVal = null): ?string
    {
        $urls = self::remoteUrlsForListing($listingKey, $imageVal);

        return $urls[$index] ?? null;
    }

    public static function listingHasImage(string $listingKey, ?string $imageVal = null): bool
    {
        if (SerikMediaUrl::resolveCdnUrl($imageVal) !== null) {
            return true;
        }

        $imageVal = trim((string) $imageVal);
        if ($imageVal !== '' && str_contains($imageVal, 'properties/treb/')) {
            return true;
        }

        if ($imageVal !== '' && str_starts_with($imageVal, 'http')) {
            return TrebMediaFilter::isPhotoMediaUrl($imageVal);
        }

        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '') {
            return false;
        }

        // Cache-only check — never hit AMP from a hot path (map API, list cards).
        foreach ([
            'treb_images_v6_' . $listingKey,
            'treb_property_images_v6_' . $listingKey,
            'treb_images_v5_' . $listingKey,
            'treb_property_images_' . $listingKey,
        ] as $cacheKey) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && $cached !== []) {
                return true;
            }
        }

        return false;
    }

    public static function stream(string $listingKey, string $filename, ?string $imageVal = null, ?int $maxWidth = null, bool $allowRemote = true): Response
    {
        $index = self::filenameToIndex($filename);
        if ($index === null) {
            abort(404);
        }

        $listingKey = strtoupper(preg_replace('/[^A-Z0-9]/', '', $listingKey));
        $targetWidth = TrebImageDerivative::normalizeWidth($maxWidth);

        if ($targetWidth !== null) {
            $cached = TrebImageDerivative::readCached($listingKey, $filename, $targetWidth);
            if ($cached !== null) {
                return response($cached, 200, self::imageHeaders('image/webp', immutable: true));
            }
        }

        self::discardUnusablePublicFile($listingKey, $filename);

        $saved = self::savedPublicFile($listingKey, $filename);
        if ($saved !== null) {
            return response()->file($saved, self::imageHeaders(self::guessContentType($saved, ''), immutable: true));
        }

        if (! $allowRemote) {
            abort(404);
        }

        $fetched = self::fetchRemoteImage($listingKey, $index, $imageVal);
        if ($fetched === null && $index === 0) {
            $fetched = self::fetchFirstAvailableGalleryImage($listingKey, $imageVal);
        }
        if ($fetched === null) {
            abort(404);
        }

        $remoteUrl = $fetched['url'];
        $body = $fetched['body'];
        $contentType = $fetched['content_type'];

        if ($index === 0 && $fetched['index'] === 0) {
            self::maybePersistCoverUrl($listingKey, $remoteUrl);
        }

        if ($targetWidth === null && $fetched['index'] === $index) {
            self::writePublicFile($listingKey, $filename, $body);
        }

        if ($targetWidth !== null) {
            $derivative = TrebImageDerivative::encodeForWidth($body, $targetWidth);
            if ($derivative !== null) {
                TrebImageDerivative::writeCached($listingKey, $filename, $targetWidth, $derivative);
                $body = $derivative;
                $contentType = 'image/webp';
            }
        }

        return response($body, 200, self::imageHeaders($contentType, immutable: $targetWidth !== null));
    }

    private static function savedPublicFile(string $listingKey, string $filename): ?string
    {
        $path = public_path('storage/properties/treb/' . $listingKey . '/' . strtolower($filename));
        if (! is_file($path)) {
            return null;
        }

        $size = filesize($path);

        return $size !== false && $size > 500 ? $path : null;
    }

    private static function discardUnusablePublicFile(string $listingKey, string $filename): void
    {
        $path = public_path('storage/properties/treb/' . $listingKey . '/' . strtolower($filename));
        if (! is_file($path)) {
            return;
        }

        $size = filesize($path);
        if ($size !== false && $size > 500) {
            return;
        }

        @unlink($path);
    }

    private static function firstUsableGalleryIndex(string $listingKey): ?int
    {
        for ($index = 1; $index <= 40; $index++) {
            $filename = sprintf('%02d.webp', $index);
            self::discardUnusablePublicFile($listingKey, $filename);
            if (self::savedPublicFile($listingKey, $filename) !== null) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return array{url: string, body: string, content_type: string, index: int}|null
     */
    private static function fetchRemoteImage(string $listingKey, int $index, ?string $imageVal): ?array
    {
        $remoteUrl = self::remoteUrlAtIndex($listingKey, $index, $imageVal);
        if ($remoteUrl === null || $remoteUrl === '') {
            return null;
        }

        $response = Http::timeout(8)
            ->connectTimeout(4)
            ->retry(1, 200, throw: false)
            ->withHeaders(['User-Agent' => 'SerikRealty/1.0'])
            ->get($remoteUrl);

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();
        if (strlen($body) < 500) {
            return null;
        }

        $contentType = trim((string) ($response->header('Content-Type') ?? ''));
        if ($contentType === '' || $contentType === 'application/octet-stream') {
            $contentType = self::guessContentType($remoteUrl, $body);
        }

        return [
            'url' => $remoteUrl,
            'body' => $body,
            'content_type' => $contentType,
            'index' => $index,
        ];
    }

    /**
     * @return array{url: string, body: string, content_type: string, index: int}|null
     */
    private static function fetchFirstAvailableGalleryImage(string $listingKey, ?string $imageVal): ?array
    {
        $urls = self::remoteUrlsForListing($listingKey, $imageVal);
        foreach (array_keys($urls) as $index) {
            $index = (int) $index;
            if ($index === 0) {
                continue;
            }

            $filename = sprintf('%02d.webp', $index);
            $saved = self::savedPublicFile($listingKey, $filename);
            if ($saved !== null) {
                $body = (string) file_get_contents($saved);
                if (strlen($body) > 500) {
                    return [
                        'url' => $urls[$index],
                        'body' => $body,
                        'content_type' => self::guessContentType($saved, $body),
                        'index' => $index,
                    ];
                }
            }

            $fetched = self::fetchRemoteImage($listingKey, $index, $imageVal);
            if ($fetched !== null) {
                return $fetched;
            }
        }

        return null;
    }

    private static function writePublicFile(string $listingKey, string $filename, string $body): void
    {
        if (strlen($body) < 500) {
            return;
        }

        $dir = public_path('storage/properties/treb/' . $listingKey);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return;
        }

        $path = $dir . DIRECTORY_SEPARATOR . strtolower($filename);
        if (is_file($path) && (int) filesize($path) > 500) {
            return;
        }

        @file_put_contents($path, $body);
    }

    /**
     * @return array<string, string>
     */
    private static function imageHeaders(string $contentType, bool $immutable = false): array
    {
        return [
            'Content-Type' => $contentType,
            'Cache-Control' => $immutable
                ? 'public, max-age=31536000, immutable'
                : 'public, max-age=86400, stale-while-revalidate=604800',
            'X-Serik-Image-Source' => 'treb-cdn-proxy',
        ];
    }

    /**
     * After a successful proxy fetch, store the CDN URL so list cards do not
     * depend on a detail-page visit to populate image_val.
     */
    private static function maybePersistCoverUrl(string $listingKey, string $cdnUrl): void
    {
        $listingKey = strtoupper(trim($listingKey));
        $cdnUrl = trim($cdnUrl);
        if ($listingKey === '' || $cdnUrl === '') {
            return;
        }

        Property::query()
            ->where('external_id', $listingKey)
            ->where(function ($query): void {
                $query->whereNull('image_val')
                    ->orWhere('image_val', '=', '');
            })
            ->limit(1)
            ->update(['image_val' => $cdnUrl]);
    }

    private static function guessContentType(string $url, string $body): string
    {
        $url = strtolower($url);
        if (str_contains($url, '.png')) {
            return 'image/png';
        }
        if (str_contains($url, '.webp')) {
            return 'image/webp';
        }
        if (str_contains($url, '.gif')) {
            return 'image/gif';
        }

        if (str_starts_with($body, "\x89PNG")) {
            return 'image/png';
        }
        if (str_starts_with($body, 'GIF')) {
            return 'image/gif';
        }
        if (str_starts_with($body, 'RIFF') && str_contains(substr($body, 0, 16), 'WEBP')) {
            return 'image/webp';
        }

        return 'image/jpeg';
    }
}
