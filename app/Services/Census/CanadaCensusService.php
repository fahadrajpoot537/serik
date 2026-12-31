<?php

namespace App\Services\Census;

use Botble\RealEstate\Models\Property;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CanadaCensusService
{
    public const STATUS_OK = 'ok';

    public const STATUS_MISSING_ADDRESS = 'missing_address';

    public const STATUS_GEOCODE_UNAVAILABLE = 'geocode_unavailable';

    public const STATUS_GEOGRAPHY_UNAVAILABLE = 'geography_unavailable';

    public const STATUS_CENSUS_UNAVAILABLE = 'census_unavailable';

    public const STATUS_WARMING = 'warming';

    public const PROPERTY_CACHE_VERSION = 'v18';

    public static function propertyCacheKey(int $propertyId): string
    {
        return 'census:property:' . $propertyId . ':' . self::PROPERTY_CACHE_VERSION;
    }

    /**
     * Absolute wall-clock deadline for one HTTP census compute.
     * IIS/proxy often cuts ~100s; leave room for ADA/CSD after a slow DA.
     */
    protected ?float $requestDeadlineAt = null;

    /**
     * Full pipeline for a property detail page (cached).
     *
     * @return array<string, mixed>
     */
    public function getPropertyCensusData(Property $property): array
    {
        $propertyId = (int) $property->getKey();
        $ttl = max(3600, (int) config('census.cache_ttl', 2592000));
        $cacheKey = self::propertyCacheKey($propertyId);

        $cached = Cache::get($cacheKey);
        if ($this->isUsableCachedPayload($cached)) {
            return $cached;
        }

        // Keep under typical reverse-proxy kill (~100s): DA probe then ADA/CSD.
        $this->requestDeadlineAt = microtime(true) + (app()->environment('local') ? 95.0 : 82.0);

        // Lock must outlive the compute window (+ small buffer).
        $lock = Cache::lock('serik:cache:sf:' . md5($cacheKey), 90);

        try {
            $payload = $lock->block(app()->environment('local') ? 5 : 75, function () use ($cacheKey, $ttl, $property) {
                $again = Cache::get($cacheKey);
                if ($this->isUsableCachedPayload($again)) {
                    return $again;
                }

                $computed = $this->computeForProperty($property);
                $status = $computed['status'] ?? null;
                if ($status === self::STATUS_OK && $this->payloadHasCoreMetrics($computed) && $this->payloadHasCharts($computed)) {
                    Cache::put($cacheKey, $computed, $ttl);
                } elseif ($status === self::STATUS_OK && $this->payloadHasCoreMetrics($computed)) {
                    // Cards without chart tabs are incomplete. Keep a short copy for
                    // diagnostics, but do not treat it as a finished neighbourhood profile.
                    Log::warning('census.property.charts_missing', [
                        'property_id' => (int) $property->getKey(),
                        'charts' => is_array($computed['charts'] ?? null) ? count($computed['charts']) : 0,
                    ]);
                    Cache::put($cacheKey, $computed, 180);
                } elseif ($status === self::STATUS_OK) {
                    Log::warning('census.property.metrics_missing', [
                        'property_id' => (int) $property->getKey(),
                    ]);
                    $computed = $this->errorPayload(self::STATUS_CENSUS_UNAVAILABLE, [
                        'property_id' => (int) $property->getKey(),
                        'message' => 'Census data temporarily unavailable.',
                    ]);
                } elseif (in_array($status, [self::STATUS_MISSING_ADDRESS, self::STATUS_GEOCODE_UNAVAILABLE], true)) {
                    // Permanent for this listing. A StatCan timeout is not cached, so the next view retries.
                    Cache::put($cacheKey, $computed, 3600);
                }

                return $computed;
            });
        } catch (LockTimeoutException $e) {
            // Another request already holds the StatCan fetch. Do not start a second one.
            $again = Cache::get($cacheKey);
            if ($this->isUsableCachedPayload($again)) {
                return $again;
            }

            return [
                'status' => self::STATUS_WARMING,
                'message' => 'Loading neighbourhood demographics…',
                'metrics' => [],
                'charts' => [],
            ];
        } catch (Throwable $e) {
            Log::warning('census.property.lock_failed', [
                'property_id' => $propertyId,
                'message' => $e->getMessage(),
            ]);

            $again = Cache::get($cacheKey);
            if ($this->isUsableCachedPayload($again)) {
                return $again;
            }

            return $this->computeForProperty($property);
        } finally {
            $this->requestDeadlineAt = null;
        }

        return is_array($payload) ? $payload : $this->errorPayload(self::STATUS_CENSUS_UNAVAILABLE);
    }

    protected function secondsUntilDeadline(float $fallback): float
    {
        if ($this->requestDeadlineAt === null) {
            return $fallback;
        }

        return max(0.0, min($fallback, $this->requestDeadlineAt - microtime(true)));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function cacheTtlForPayload(array $payload, int $ttl): int
    {
        if (($payload['status'] ?? null) !== self::STATUS_OK) {
            return min(300, $ttl);
        }

        $charts = $payload['charts'] ?? null;
        $chartCount = is_array($charts) ? count($charts) : 0;
        $expected = count(config('census.charts', []));
        // Age/Education/etc. missing → short TTL so warm/API can complete tabs.
        if ($chartCount < max(3, (int) floor($expected * 0.5))) {
            return min(900, $ttl);
        }

        return $ttl;
    }

    /**
     * @param  mixed  $cached
     */
    protected function isUsableCachedPayload(mixed $cached): bool
    {
        if (! is_array($cached) || ! isset($cached['status'])) {
            return false;
        }

        if (($cached['status'] ?? null) !== self::STATUS_OK) {
            return true;
        }

        return $this->payloadHasCoreMetrics($cached) && $this->payloadHasCharts($cached);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function payloadHasCoreMetrics(array $payload): bool
    {
        foreach (($payload['metrics'] ?? []) as $metric) {
            if (! is_array($metric)) {
                continue;
            }
            if (($metric['key'] ?? '') === 'population_2021' && ! empty($metric['available'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, float|int|string|null>  $values
     */
    protected function profileHasCoreMetrics(array $values): bool
    {
        return $this->num($values, (string) (config('census.characteristics.population_2021') ?? '1')) !== null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function payloadHasCharts(array $payload): bool
    {
        $charts = $payload['charts'] ?? null;
        $expected = count(config('census.charts', []));
        $need = max(8, (int) floor(max(1, $expected) * 0.8));

        return is_array($charts) && count($charts) >= $need;
    }

    /**
     * @param  array<string, float|int|string|null>  $values
     */
    protected function profileHasChartCoverage(array $values): bool
    {
        $groups = $this->collectChartIdGroups();
        if ($groups === []) {
            return true;
        }

        $hit = 0;
        foreach ($groups as $group) {
            foreach ($group as $id) {
                if ($this->num($values, (string) $id) !== null) {
                    $hit++;
                    break;
                }
            }
        }

        $need = max(8, (int) floor(count($groups) * 0.8));

        return $hit >= $need;
    }

    public function isCompleteCensusPayload(mixed $payload): bool
    {
        return is_array($payload)
            && ($payload['status'] ?? null) === self::STATUS_OK
            && $this->payloadHasCoreMetrics($payload)
            && $this->payloadHasCharts($payload);
    }

    /**
     * @return array<string, mixed>
     */
    protected function computeForProperty(Property $property): array
    {
        $address = $this->buildAddress($property);
        if ($address === '') {
            return $this->errorPayload(self::STATUS_MISSING_ADDRESS, [
                'property_id' => (int) $property->getKey(),
                'message' => 'Census data unavailable for this property.',
            ]);
        }

        $coords = $this->resolveCoordinates($property, $address);
        if ($coords === null) {
            return $this->errorPayload(self::STATUS_GEOCODE_UNAVAILABLE, [
                'property_id' => (int) $property->getKey(),
                'address' => $address,
                'message' => 'Census data unavailable for this property.',
            ]);
        }

        $lat = (float) $coords['lat'];
        $lng = (float) $coords['lng'];
        $daGeo = $this->findDisseminationArea($lat, $lng);

        $resolved = $this->resolveCensusProfileForPoint($lat, $lng, $daGeo);
        if ($resolved === null) {
            return $this->errorPayload(self::STATUS_CENSUS_UNAVAILABLE, [
                'property_id' => (int) $property->getKey(),
                'address' => $address,
                'latitude' => $lat,
                'longitude' => $lng,
                'dauid' => $daGeo['dauid'] ?? null,
                'dguid' => $daGeo['dguid'] ?? null,
                'pruid' => $daGeo['pruid'] ?? null,
                'message' => 'Census data temporarily unavailable.',
            ]);
        }

        $profile = $resolved['profile'];
        $metrics = $this->calculateMetrics($profile['values'] ?? []);
        $charts = $this->buildCharts($profile['values'] ?? [], $profile['rates'] ?? []);
        $dguid = (string) $resolved['dguid'];

        return [
            'status' => self::STATUS_OK,
            'message' => null,
            'property_id' => (int) $property->getKey(),
            'address' => $address,
            'latitude' => $lat,
            'longitude' => $lng,
            'dauid' => (string) ($daGeo['dauid'] ?? $resolved['geo_id'] ?? ''),
            'dguid' => $dguid,
            'pruid' => (string) ($daGeo['pruid'] ?? $resolved['pruid'] ?? ''),
            'geography_level' => (string) $resolved['level'],
            'metrics' => $metrics,
            'charts' => $charts,
            'categories' => $this->buildCategorySnapshot($profile['values'] ?? []),
            'source' => 'Statistics Canada — 2021 Census',
            'source_url' => $this->profilePageUrl($dguid),
            'synced_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Try SDMX profile dataflows in configured order (DA → ADA → CSD).
     * DF_DA can hang with 0 bytes; a healthy DA response often takes 12–17s.
     * ADA/CSD stay as fallback when DA is unreachable.
     *
     * @param  array{dauid: string, dguid: string, pruid: string}|null  $daGeo
     * @return array{profile: array{values: array}, dguid: string, level: string, geo_id: string, pruid: string}|null
     */
    protected function resolveCensusProfileForPoint(float $lat, float $lng, ?array $daGeo): ?array
    {
        $levels = config('census.statcan.profile_levels', ['da', 'ada', 'csd']);
        if (! is_array($levels) || $levels === []) {
            $levels = ['da', 'ada', 'csd'];
        }

        foreach ($levels as $level) {
            $level = strtolower(trim((string) $level));
            // Need headroom for at least one SDMX round-trip + geography lookup.
            if ($this->secondsUntilDeadline(99) < 8.0) {
                Log::info('census.profile.deadline_skip_remaining', [
                    'next_level' => $level,
                    'remaining' => round($this->secondsUntilDeadline(99), 2),
                ]);
                break;
            }

            $candidate = match ($level) {
                'da' => $daGeo !== null ? [
                    'dguid' => (string) $daGeo['dguid'],
                    'geo_id' => (string) $daGeo['dauid'],
                    'pruid' => (string) $daGeo['pruid'],
                ] : null,
                'ada' => $this->findBoundaryGeo($lat, $lng, 'ada'),
                'csd' => $this->findBoundaryGeo($lat, $lng, 'csd'),
                default => null,
            };

            if ($candidate === null || ($candidate['dguid'] ?? '') === '') {
                continue;
            }

            $baseUrl = (string) (config('census.statcan.profile_urls.' . $level)
                ?: config('census.statcan.profile_url'));
            if ($baseUrl === '') {
                continue;
            }

            $profile = $this->getCensusProfileCached((string) $candidate['dguid'], $baseUrl, $level);
            if ($profile === null) {
                Log::info('census.profile.level_miss', [
                    'level' => $level,
                    'dguid' => $candidate['dguid'],
                ]);

                continue;
            }

            Log::info('census.profile.level_hit', [
                'level' => $level,
                'dguid' => $candidate['dguid'],
            ]);

            return [
                'profile' => $profile,
                'dguid' => (string) $candidate['dguid'],
                'level' => $level,
                'geo_id' => (string) ($candidate['geo_id'] ?? ''),
                'pruid' => (string) ($candidate['pruid'] ?? ''),
            ];
        }

        if ($daGeo === null) {
            Log::warning('census.geography.all_levels_failed', ['lat' => $lat, 'lng' => $lng]);
        }

        return null;
    }

    /**
     * Point-in-polygon for ADA (layer 10) or CSD (layer 9).
     *
     * @return array{dguid: string, geo_id: string, pruid: string}|null
     */
    public function findBoundaryGeo(float $lat, float $lng, string $level): ?array
    {
        $level = strtolower($level);
        $layer = match ($level) {
            'ada' => (int) config('census.statcan.ada_layer', 10),
            'csd' => (int) config('census.statcan.csd_layer', 9),
            default => 0,
        };
        if ($layer < 1) {
            return null;
        }

        $cacheKey = 'census:' . $level . ':' . round($lat, 5) . ':' . round($lng, 5) . ':v8';
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ! empty($cached['dguid'])) {
            return $cached;
        }

        $stored = $this->durableStore()->getPoint($level, $lat, $lng);
        if (is_array($stored) && ! empty($stored['dguid'])) {
            Cache::put($cacheKey, $stored, max(3600, (int) config('census.cache_ttl', 2592000)));

            return $stored;
        }

        $identify = rtrim((string) config('census.statcan.da_identify_url'), '/');
        $url = str_ends_with($identify, '/identify')
            ? substr($identify, 0, -strlen('identify')) . $layer . '/query'
            : 'https://geo.statcan.gc.ca/geo_wa/rest/services/2021/Digital_boundary_files/MapServer/' . $layer . '/query';

        $outFields = $level === 'ada' ? 'ADAUID,DGUID,PRUID' : 'CSDUID,DGUID,PRUID';
        $params = [
            'geometry' => $lng . ',' . $lat,
            'geometryType' => 'esriGeometryPoint',
            'inSR' => '4326',
            'spatialRel' => 'esriSpatialRelIntersects',
            'outFields' => $outFields,
            'returnGeometry' => 'false',
            'f' => 'json',
        ];

        $verify = (bool) config('census.statcan.geo_ssl_verify', true);
        if (app()->environment('local')) {
            $verify = false;
        }

        $lastError = null;
        $body = $this->requestStatCanGeo($url, $params, $verify, $lastError, 'features');
        if ($body === null && $verify) {
            $body = $this->requestStatCanGeo($url, $params, false, $lastError, 'features');
        }
        if ($body === null) {
            Log::warning('census.' . $level . '.no_result', [
                'lat' => $lat,
                'lng' => $lng,
                'error' => $lastError,
            ]);

            return null;
        }

        $json = json_decode($body, true);
        $attrs = $json['features'][0]['attributes'] ?? null;
        if (! is_array($attrs)) {
            return null;
        }

        $dguid = trim((string) ($attrs['DGUID'] ?? ''));
        $geoId = trim((string) ($attrs[$level === 'ada' ? 'ADAUID' : 'CSDUID'] ?? ''));
        $pruid = trim((string) ($attrs['PRUID'] ?? ''));
        if ($dguid === '') {
            return null;
        }
        if ($pruid === '' && $geoId !== '' && strlen($geoId) >= 2) {
            $pruid = substr($geoId, 0, 2);
        }

        $geo = [
            'dguid' => $dguid,
            'geo_id' => $geoId,
            'pruid' => $pruid,
        ];
        Cache::put($cacheKey, $geo, max(3600, (int) config('census.cache_ttl', 2592000)));
        $this->durableStore()->putPoint($level, $lat, $lng, $geo);

        return $geo;
    }

    public function buildAddress(Property $property): string
    {
        $parts = [];

        try {
            if (class_exists(\Theme\homzen\Supports\TrebPropertyHelper::class)) {
                $helper = \Theme\homzen\Supports\TrebPropertyHelper::class;
                $listingKey = trim((string) ($property->external_id ?? ''));
                $localData = $helper::dbRowToLocalArray($property);
                $record = $listingKey !== ''
                    ? $helper::resolveFactRecordForDetail($listingKey, $localData)
                    : $localData;

                if (is_array($record) && $record !== []) {
                    // Civic street only — unit tokens make geocoders pick the wrong point/DA.
                    $street = $this->stripLeadingUnit(trim((string) $helper::formatStreetLine($record)));
                    $line = (string) $helper::formatLocationLine($record);
                    $postal = trim((string) ($record['PostalCode'] ?? $property->zip_code ?? ''));
                    foreach ([$street, $line, $postal, 'Canada'] as $p) {
                        $p = trim((string) $p);
                        if ($p !== '') {
                            $parts[] = $p;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            Log::debug('census.address.treb_failed', [
                'property_id' => $property->getKey(),
                'message' => $e->getMessage(),
            ]);
        }

        if ($parts === []) {
            $google = trim((string) ($property->google_formatted_address ?? ''));
            if ($google !== '') {
                return $this->sanitizeAddress($this->stripLeadingUnit($google));
            }

            $location = trim((string) ($property->location ?? ''));
            if ($location !== '') {
                $parts[] = $this->stripLeadingUnit($location);
            } else {
                $name = trim((string) ($property->name ?? ''));
                $city = trim((string) ($property->cityName ?? ''));
                $zip = trim((string) ($property->zip_code ?? ''));
                foreach ([$this->stripLeadingUnit($name), $city, $zip, 'Canada'] as $p) {
                    if ($p !== '') {
                        $parts[] = $p;
                    }
                }
            }
        }

        $joined = implode(', ', array_values(array_unique($parts)));

        return $this->sanitizeAddress($joined);
    }

    /**
     * Drop unit tokens that confuse geocoders.
     * "412 - 455 Rosewell" → "455 Rosewell"
     * "448 Burnhamthorpe Rd W 5611" → "448 Burnhamthorpe Rd W"
     */
    protected function stripLeadingUnit(string $address): string
    {
        $address = trim($address);
        $address = preg_replace('/^(?:unit|apt|suite|#)?\s*\d+\s*[-–]\s*/i', '', $address) ?? $address;
        // Trailing condo/unit number after a street suffix word.
        $address = preg_replace(
            '/\s+\d{1,6}\s*(?=,|$)/',
            '',
            $address,
            1
        ) ?? $address;

        return trim(preg_replace('/\s+/', ' ', $address) ?? $address);
    }

    protected function sanitizeAddress(string $address): string
    {
        $address = trim(preg_replace('/\s+/', ' ', $address) ?? '');
        $address = strip_tags($address);

        return mb_substr($address, 0, 300);
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    public function resolveCoordinates(Property $property, string $address): ?array
    {
        // Geocode the civic building address first. Listing pins are often on a
        // neighbouring DA (condo unit vs street number), which skews percents vs HouseSigma.
        $geo = $this->geocodeAddress($address);
        if ($geo !== null) {
            return $geo;
        }

        $lat = $this->toFloatOrNull($property->latitude ?? null);
        $lng = $this->toFloatOrNull($property->longitude ?? null);

        if ($lat !== null && $lng !== null && $this->isCanadianCoordinate($lat, $lng)) {
            return ['lat' => $lat, 'lng' => $lng];
        }

        return null;
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    public function geocodeAddress(string $address): ?array
    {
        $apiKey = trim((string) config('census.geoapify.api_key'));
        if ($apiKey === '' || $address === '') {
            Log::warning('census.geoapify.missing_key_or_address');

            return null;
        }

        $cacheKey = 'census:geocode:' . md5(mb_strtolower($address));
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['lat'], $cached['lng'])) {
            return ['lat' => (float) $cached['lat'], 'lng' => (float) $cached['lng']];
        }

        $stored = $this->durableStore()->getGeocode($address);
        if (is_array($stored) && isset($stored['lat'], $stored['lng'])) {
            Cache::put($cacheKey, $stored, max(3600, (int) config('census.cache_ttl', 2592000)));

            return $stored;
        }

        try {
            $response = Http::timeout((int) config('census.geoapify.timeout', 12))
                ->acceptJson()
                ->get((string) config('census.geoapify.geocode_url'), [
                    'text' => $address,
                    'filter' => 'countrycode:ca',
                    'limit' => 1,
                    'format' => 'json',
                    'apiKey' => $apiKey,
                ]);

            if (! $response->successful()) {
                Log::warning('census.geoapify.http_failed', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            $results = $response->json('results') ?? $response->json('features');
            $lat = null;
            $lng = null;

            if (is_array($results) && isset($results[0])) {
                $first = $results[0];
                if (isset($first['lat'], $first['lon'])) {
                    $lat = (float) $first['lat'];
                    $lng = (float) $first['lon'];
                } elseif (isset($first['geometry']['coordinates'][0], $first['geometry']['coordinates'][1])) {
                    $lng = (float) $first['geometry']['coordinates'][0];
                    $lat = (float) $first['geometry']['coordinates'][1];
                }
            }

            if ($lat === null || $lng === null || ! $this->isCanadianCoordinate($lat, $lng)) {
                Log::info('census.geoapify.no_result');

                return null;
            }

            $coords = ['lat' => $lat, 'lng' => $lng];
            Cache::put($cacheKey, $coords, max(3600, (int) config('census.cache_ttl', 2592000)));
            $this->durableStore()->putGeocode($address, (float) $coords['lat'], (float) $coords['lng']);

            return $coords;
        } catch (Throwable $e) {
            Log::warning('census.geoapify.exception', ['message' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @return array{dauid: string, dguid: string, pruid: string}|null
     */
    public function findDisseminationArea(float $lat, float $lng): ?array
    {
        $cacheKey = 'census:da:' . round($lat, 5) . ':' . round($lng, 5);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ! empty($cached['dguid'])) {
            return $cached;
        }

        $stored = $this->durableStore()->getPoint('da', $lat, $lng);
        if (is_array($stored) && ! empty($stored['dguid'])) {
            Cache::put($cacheKey, $stored, max(3600, (int) config('census.cache_ttl', 2592000)));

            return $stored;
        }

        $verify = (bool) config('census.statcan.geo_ssl_verify', true);
        // Local Windows TLS inspection often breaks StatCan's cert chain.
        if (app()->environment('local') && ! $verify) {
            $verify = false;
        }

        $lastError = null;
        $fromQuery = $this->queryDisseminationArea($lat, $lng, $verify, $lastError);
        if ($fromQuery !== null) {
            Cache::put($cacheKey, $fromQuery, max(3600, (int) config('census.cache_ttl', 2592000)));
            $this->durableStore()->putPoint('da', $lat, $lng, $fromQuery);

            return $fromQuery;
        }

        $url = (string) config('census.statcan.da_identify_url');
        if ($url === '') {
            Log::warning('census.da.missing_url');

            return null;
        }

        // Inside a page warm, one identify is enough. Extra deltas used to burn the ADA budget.
        $deltas = $this->requestDeadlineAt !== null ? [0.002] : [0.0008, 0.002, 0.005];

        foreach ($deltas as $delta) {
            $params = [
                'geometry' => $lng . ',' . $lat,
                'geometryType' => 'esriGeometryPoint',
                'sr' => '4326',
                'layers' => (string) config('census.statcan.da_layer', 'all:12'),
                'tolerance' => 1,
                'mapExtent' => ($lng - $delta) . ',' . ($lat - $delta) . ',' . ($lng + $delta) . ',' . ($lat + $delta),
                'imageDisplay' => '400,400,96',
                'returnGeometry' => 'false',
                'f' => 'json',
            ];

            $body = $this->requestStatCanGeo($url, $params, $verify, $lastError);
            if ($body === null && $verify && app()->environment('local')) {
                Log::warning('census.da.ssl_retry_local', ['error' => $lastError]);
                $body = $this->requestStatCanGeo($url, $params, false, $lastError);
            }

            if ($body === null) {
                continue;
            }

            $json = json_decode($body, true);
            $results = is_array($json) ? ($json['results'] ?? null) : null;
            if (! is_array($results) || $results === []) {
                continue;
            }

            $geo = $this->geoFromIdentifyResults($results);
            if ($geo === null) {
                continue;
            }

            Cache::put($cacheKey, $geo, max(3600, (int) config('census.cache_ttl', 2592000)));
            $this->durableStore()->putPoint('da', $lat, $lng, $geo);

            return $geo;
        }

        Log::warning('census.da.no_result', [
            'lat' => $lat,
            'lng' => $lng,
            'error' => $lastError,
        ]);

        return null;
    }

    /**
     * Point-in-polygon on DA layer 12 (avoids Identify returning Province as result[0]).
     *
     * @return array{dauid: string, dguid: string, pruid: string}|null
     */
    protected function queryDisseminationArea(float $lat, float $lng, bool $verify, ?string &$lastError): ?array
    {
        $identify = rtrim((string) config('census.statcan.da_identify_url'), '/');
        $url = str_ends_with($identify, '/identify')
            ? substr($identify, 0, -strlen('identify')) . '12/query'
            : 'https://geo.statcan.gc.ca/geo_wa/rest/services/2021/Digital_boundary_files/MapServer/12/query';

        // Plain "lng,lat" — JSON geometry objects currently 500 on StatCan's adaptor.
        $params = [
            'geometry' => $lng . ',' . $lat,
            'geometryType' => 'esriGeometryPoint',
            'inSR' => '4326',
            'spatialRel' => 'esriSpatialRelIntersects',
            'outFields' => 'DAUID,DGUID,PRUID',
            'returnGeometry' => 'false',
            'f' => 'json',
        ];

        $body = $this->requestStatCanGeo($url, $params, $verify, $lastError, 'features');
        if ($body === null && $verify && app()->environment('local')) {
            $body = $this->requestStatCanGeo($url, $params, false, $lastError, 'features');
        }
        if ($body === null) {
            return null;
        }

        $json = json_decode($body, true);
        $attrs = $json['features'][0]['attributes'] ?? null;
        if (! is_array($attrs)) {
            return null;
        }

        return $this->normalizeDaGeo($attrs);
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @return array{dauid: string, dguid: string, pruid: string}|null
     */
    protected function geoFromIdentifyResults(array $results): ?array
    {
        foreach ($results as $result) {
            $layer = strtoupper((string) ($result['layerName'] ?? ''));
            $attrs = is_array($result['attributes'] ?? null) ? $result['attributes'] : [];
            $dauid = (string) ($attrs['DAUID'] ?? '');
            $isDa = str_contains($layer, 'DA -') || str_contains($layer, 'DA—') || preg_match('/^\d{8}$/', $dauid);
            if (! $isDa) {
                continue;
            }

            $geo = $this->normalizeDaGeo($attrs + ['value' => $result['value'] ?? '']);
            if ($geo !== null) {
                return $geo;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @return array{dauid: string, dguid: string, pruid: string}|null
     */
    protected function normalizeDaGeo(array $attrs): ?array
    {
        $dauid = (string) ($attrs['DAUID'] ?? $attrs['value'] ?? '');
        $dguid = (string) ($attrs['DGUID'] ?? '');
        $pruid = (string) ($attrs['PRUID'] ?? '');

        if ($dguid === '' && preg_match('/^\d{8}$/', $dauid)) {
            $dguid = '2021S0512' . $dauid;
        }

        if ($dauid === '' && preg_match('/^2021S0512(\d{8})$/', $dguid, $m)) {
            $dauid = $m[1];
        }

        if ($dguid === '' || $dauid === '' || ! preg_match('/^\d{8}$/', $dauid)) {
            return null;
        }

        if ($pruid === '' && strlen($dauid) >= 2) {
            $pruid = substr($dauid, 0, 2);
        }

        return [
            'dauid' => $dauid,
            'dguid' => $dguid,
            'pruid' => $pruid,
        ];
    }

    /**
     * Prefer cURL for StatCan geo (Laravel HTTP + Accept: application/json is flaky with their ArcGIS adaptor).
     *
     * @param  array<string, scalar>  $params
     */
    protected function requestStatCanGeo(string $url, array $params, bool $verify, ?string &$lastError, string $okNeedle = 'results'): ?string
    {
        $fullUrl = $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
        $timeout = app()->environment('local')
            ? 8
            : 8;
        if ($this->requestDeadlineAt !== null) {
            $timeout = max(4, min($timeout, (int) floor($this->secondsUntilDeadline((float) $timeout))));
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($fullUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_HTTPHEADER => ['User-Agent: SerikRealtyCensus/1.0 (+https://serik.ca)'],
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($body === false || $code < 200 || $code >= 300 || ! is_string($body) || ! str_contains($body, $okNeedle)) {
                $lastError = $err !== '' ? $err : ('HTTP ' . $code);

                return null;
            }

            return $body;
        }

        try {
            $response = $this->httpClient($verify)->get($url, $params);
            if (! $response->successful() || ! str_contains($response->body(), 'results')) {
                $lastError = 'HTTP ' . $response->status();

                return null;
            }

            return $response->body();
        } catch (Throwable $e) {
            $lastError = $e->getMessage();

            return null;
        }
    }

    /**
     * @return array{values: array<string, float|int|string|null>, raw_keys?: array}|null
     */
    public function getCensusProfileCached(string $dguid, ?string $profileBaseUrl = null, string $level = 'da'): ?array
    {
        $dguid = trim($dguid);
        if ($dguid === '') {
            return null;
        }

        $cacheKey = 'census:dguid:' . $dguid . ':v14';
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['values']) && $this->profileHasCoreMetrics($cached['values']) && $this->profileHasChartCoverage($cached['values'])) {
            return $cached;
        }

        $stored = $this->durableStore()->getProfile($dguid);
        if (is_array($stored) && isset($stored['values']) && $this->profileHasCoreMetrics($stored['values']) && $this->profileHasChartCoverage($stored['values'])) {
            $ttl = max(3600, (int) config('census.cache_ttl', 2592000));
            Cache::put($cacheKey, $stored, $ttl);

            return $stored;
        }

        $profile = $this->getCensusProfile($dguid, $profileBaseUrl, $level);
        if ($profile === null || ! $this->profileHasCoreMetrics($profile['values'] ?? [])) {
            // Brief negative cache — avoids hammering StatCan / max_execution FatalErrors.
            Cache::put($cacheKey . ':miss', 1, 90);

            return null;
        }

        $ttl = $this->profileHasChartCoverage($profile['values'] ?? [])
            ? max(3600, (int) config('census.cache_ttl', 2592000))
            : 180;
        Cache::put($cacheKey, $profile, $ttl);
        if ($this->profileHasChartCoverage($profile['values'] ?? [])) {
            $this->durableStore()->putProfile($dguid, $level, $profile);
        }

        return $profile;
    }

    /**
     * @return array{values: array<string, float|int|string|null>, rates: array<string, float>}|null
     */
    public function getCensusProfile(string $dguid, ?string $profileBaseUrl = null, string $level = 'da'): ?array
    {
        $base = rtrim((string) ($profileBaseUrl ?: config('census.statcan.profile_url')), '/');
        if ($base === '') {
            Log::warning('census.profile.missing_url');

            return null;
        }

        if (Cache::get('census:dguid:' . $dguid . ':v14:miss')) {
            return null;
        }

        // Summary metrics FIRST (HouseSigma top cards), then complete chart groups.
        // Charts-first previously starved population/income/renters/etc. → all N/A.
        $chartGroups = $this->collectChartIdGroups();
        $chartIdsFlat = [];
        foreach ($chartGroups as $group) {
            foreach ($group as $id) {
                $chartIdsFlat[$id] = true;
            }
        }
        // Always request the full metric ID set first (overlap with charts is fine / cacheable).
        $metricIds = array_values(array_unique(array_filter(array_map(
            'strval',
            array_values(config('census.characteristics', []))
        ))));
        $fetchGroups = [];
        if ($metricIds !== []) {
            $fetchGroups[] = $metricIds;
        }
        foreach ($chartGroups as $group) {
            // Skip IDs already covered by the metrics pass to keep chart chunks smaller/faster.
            $remaining = array_values(array_diff($group, $metricIds));
            if ($remaining !== []) {
                $fetchGroups[] = $remaining;
            }
        }

        if ($fetchGroups === []) {
            return null;
        }

        $values = [];
        $rates = [];
        $started = microtime(true);
        // Prefer DA when it responds, but never burn the whole HTTP budget on it —
        // live IIS often 500s around ~95–100s (Bancroft cold DA) before ADA can run.
        // Metrics-first chunks still paint cards; keep enough budget for Age/Education tabs.
        // A healthy DF_DA chunk often takes 12–17s. An 8s cap treated that as failure
        // and fell back to ADA, which is a larger area than the neighbourhood.
        $preferred = $level === 'da'
            ? (app()->environment('local') ? 62.0 : 56.0)
            : (app()->environment('local') ? 55.0 : 50.0);
        $budgetSeconds = $this->secondsUntilDeadline($preferred);
        $chunkSize = $level === 'da' ? 40 : 70;
        $consecutiveFails = 0;
        // DA can flake on the first StatCan wave. One retry still leaves time for ADA.
        $maxFails = 2;
        $metricChunkCount = $metricIds !== [] ? 1 : 0;
        if ($metricIds !== [] && count($metricIds) > $chunkSize) {
            $metricChunkCount = (int) ceil(count($metricIds) / $chunkSize);
        }
        $chunksCompleted = 0;

        // Pack groups into chunks; never split a chart group. Metrics may split by size.
        $chunks = [];
        $current = [];
        foreach ($fetchGroups as $groupIndex => $group) {
            $group = array_values(array_unique($group));
            if ($group === []) {
                continue;
            }
            if ($current !== [] && (count($current) + count($group)) > $chunkSize) {
                $chunks[] = $current;
                $current = [];
            }
            if (count($group) > $chunkSize) {
                if ($current !== []) {
                    $chunks[] = $current;
                    $current = [];
                }
                // First group is the summary-metric pass — safe to split by size.
                if ($groupIndex === 0 && $metricIds !== []) {
                    foreach (array_chunk($group, $chunkSize) as $metricChunk) {
                        $chunks[] = $metricChunk;
                    }
                    continue;
                }
                $chunks[] = $group;
                continue;
            }
            $current = array_merge($current, $group);
        }
        if ($current !== []) {
            $chunks[] = $current;
        }

        $metricIdSet = array_fill_keys($metricIds, true);
        $metricChunks = [];
        $chartChunks = [];
        foreach ($chunks as $chunk) {
            $touchesMetric = false;
            foreach ($chunk as $id) {
                if (isset($metricIdSet[(string) $id])) {
                    $touchesMetric = true;
                    break;
                }
            }
            if ($touchesMetric) {
                $metricChunks[] = $chunk;
            } else {
                $chartChunks[] = $chunk;
            }
        }

        $mergeCounts = function (?array $part) use (&$values): bool {
            if (! is_array($part) || (($part['counts'] ?? []) === [] && ($part['rates'] ?? []) === [])) {
                return false;
            }
            foreach (($part['counts'] ?? []) as $id => $val) {
                if (! array_key_exists($id, $values) || $values[$id] === null || $values[$id] === '') {
                    $values[$id] = $val;
                }
            }

            return true;
        };

        // One SDMX call for every characteristic is ~19s. The old 40-id DA
        // chunks took 34–52s because each StatCan round-trip is 11–14s.
        $allCharIds = [];
        foreach ($fetchGroups as $group) {
            foreach ($group as $id) {
                $allCharIds[(string) $id] = true;
            }
        }
        $allCharIds = array_keys($allCharIds);
        $oneShotDone = false;
        if ($allCharIds !== []) {
            $remaining = min(
                $budgetSeconds,
                $this->secondsUntilDeadline(99)
            );
            if ($remaining >= 8.0) {
                $part = $this->fetchProfileChunk($dguid, $allCharIds, $remaining, $base, $level, false);
                if ($mergeCounts($part) && $this->profileHasCoreMetrics($values) && $this->profileHasChartCoverage($values)) {
                    $oneShotDone = true;
                    $chunksCompleted++;
                }
            }
        }

        // Summary cards first, one StatCan call at a time. A 6-wide DA wave
        // often returns HTTP 0 for the metric chunk and leaves every card as N/A.
        foreach ($oneShotDone ? [] : $metricChunks as $metricChunk) {
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $remaining = min(
                    $budgetSeconds - (microtime(true) - $started),
                    $this->secondsUntilDeadline(99)
                );
                if ($remaining < 8.0) {
                    break 2;
                }
                $part = $this->fetchProfileChunk($dguid, $metricChunk, $remaining, $base, $level, false);
                if ($mergeCounts($part) && $this->profileHasCoreMetrics($values)) {
                    $chunksCompleted++;
                    break;
                }
            }
        }

        if (! $this->profileHasCoreMetrics($values)) {
            Log::warning('census.profile.metrics_missing', [
                'dguid' => $dguid,
                'level' => $level,
                'have' => count($values),
            ]);

            return null;
        }

        // Cards are in. Spend the rest of the request window on chart tabs.
        // The earlier DA cap exists so ADA can still run when metrics fail; once
        // DA metrics landed, stopping at that cap left Age/Income tabs empty.
        $chartBudgetSeconds = $this->secondsUntilDeadline(app()->environment('local') ? 90.0 : 78.0);
        $chartStarted = microtime(true);
        $failedChartChunks = [];
        foreach ($oneShotDone ? [] : array_chunk($chartChunks, 2) as $wave) {
            $elapsed = microtime(true) - $chartStarted;
            if ($elapsed >= $chartBudgetSeconds || $this->secondsUntilDeadline(1) <= 0.5) {
                Log::warning('census.profile.budget_stop', [
                    'dguid' => $dguid,
                    'level' => $level,
                    'elapsed' => round(microtime(true) - $started, 2),
                    'have' => count($values),
                ]);
                break;
            }

            $remaining = min(
                $chartBudgetSeconds - (microtime(true) - $chartStarted),
                $this->secondsUntilDeadline(99)
            );
            $parts = $this->fetchProfileChunksParallel($dguid, $wave, $remaining, $base, $level, false);
            foreach ($parts as $index => $part) {
                if ($mergeCounts(is_array($part) ? $part : null)) {
                    $chunksCompleted++;
                    continue;
                }
                if (isset($wave[$index])) {
                    $failedChartChunks[] = $wave[$index];
                }
            }
        }

        // Sequential retry: a 2-wide wave can still drop a chunk with HTTP 0.
        foreach ($oneShotDone ? [] : $failedChartChunks as $failedChunk) {
            $retryRemaining = min(
                $chartBudgetSeconds - (microtime(true) - $chartStarted),
                $this->secondsUntilDeadline(99)
            );
            if ($retryRemaining < 8.0) {
                break;
            }
            $retry = $this->fetchProfileChunk($dguid, $failedChunk, $retryRemaining, $base, $level, false);
            if ($mergeCounts($retry)) {
                $chunksCompleted++;
            }
        }

        if (! $oneShotDone && ! $this->profileHasChartCoverage($values)) {
            foreach ($chartChunks as $chartChunk) {
                $missing = false;
                foreach ($chartChunk as $id) {
                    if ($this->num($values, (string) $id) === null) {
                        $missing = true;
                        break;
                    }
                }
                if (! $missing) {
                    continue;
                }
                $retryRemaining = min(
                    $chartBudgetSeconds - (microtime(true) - $chartStarted),
                    $this->secondsUntilDeadline(99)
                );
                if ($retryRemaining < 8.0) {
                    break;
                }
                $retry = $this->fetchProfileChunk($dguid, $chartChunk, $retryRemaining, $base, $level, false);
                if ($mergeCounts($retry)) {
                    $chunksCompleted++;
                }
            }
        }

        // Small rates-only pass for religion (HouseSigma-compatible %) if time remains.
        $religionIds = ['1935', '1936', '1937', '1953', '1954', '1955', '1956', '1957', '1958', '1959'];
        $remaining = min(
            $chartBudgetSeconds - (microtime(true) - $chartStarted),
            $this->secondsUntilDeadline(99)
        );
        if ($remaining >= 8 && $values !== []) {
            $ratePart = $this->fetchProfileChunk(
                $dguid,
                $religionIds,
                $remaining,
                $base,
                $level,
                true
            );
            foreach (($ratePart['rates'] ?? []) as $id => $val) {
                if (is_numeric($val)) {
                    $rates[(string) $id] = (float) $val;
                }
            }
            foreach (($ratePart['counts'] ?? []) as $id => $val) {
                if (! array_key_exists($id, $values) || $values[$id] === null || $values[$id] === '') {
                    $values[$id] = $val;
                }
            }
        }

        if ($values === []) {
            Log::warning('census.profile.empty', ['dguid' => $dguid, 'level' => $level]);

            return null;
        }

        return ['values' => $values, 'rates' => $rates];
    }

    protected function durableStore(): CensusDurableStore
    {
        return app(CensusDurableStore::class);
    }

    /**
     * Fetch several SDMX characteristic chunks at once. Wall time is one
     * StatCan round-trip instead of one per chart.
     *
     * @param  list<list<string>>  $chunks
     * @return list<array{counts: array<string, float|int|string|null>, rates: array<string, float>}|null>
     */
    protected function fetchProfileChunksParallel(
        string $dguid,
        array $chunks,
        float $remainingBudget,
        string $profileBaseUrl,
        string $level,
        bool $withRates = false
    ): array {
        $chunks = array_values(array_filter($chunks, static fn ($chunk) => is_array($chunk) && $chunk !== []));
        if ($chunks === []) {
            return [];
        }

        if (! function_exists('curl_multi_init') || ! function_exists('curl_init')) {
            $out = [];
            foreach ($chunks as $chunk) {
                $out[] = $this->fetchProfileChunk($dguid, $chunk, $remainingBudget, $profileBaseUrl, $level, $withRates);
            }

            return $out;
        }

        $base = rtrim($profileBaseUrl, '/');
        $statKey = $withRates ? '1+2' : '1';
        $configured = (int) config('census.statcan.timeout', 45);
        $timeout = $level === 'da'
            ? 26
            : (app()->environment('local')
                ? max(14, min(26, $configured > 0 ? $configured : 26))
                : max(14, min(28, $configured > 0 ? $configured : 28)));
        $timeout = max($level === 'da' ? 8 : 3, min($timeout, (int) floor($remainingBudget)));
        $timeout = max(3, min($timeout, (int) floor($this->secondsUntilDeadline((float) $timeout))));
        $connectTimeout = app()->environment('local') ? 4 : 8;
        $verify = app()->environment('local')
            ? false
            : (bool) config('census.statcan.geo_ssl_verify', true);

        $multi = curl_multi_init();
        $handles = [];
        foreach ($chunks as $index => $chunk) {
            $charKey = implode('+', array_map('strval', $chunk));
            $full = $base . '/A5.' . $dguid . '.1.' . $charKey . '.' . $statKey . '?detail=dataonly&format=jsondata';
            $ch = curl_init($full);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'Accept-Encoding: gzip, deflate',
                    'User-Agent: SerikRealtyCensus/1.0 (+https://serik.ca)',
                ],
                CURLOPT_ENCODING => '',
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            ];
            if (defined('CURL_IPRESOLVE_V4')) {
                $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
            }
            curl_setopt_array($ch, $opts);
            curl_multi_add_handle($multi, $ch);
            $handles[$index] = $ch;
        }

        $running = null;
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $index => $ch) {
            $raw = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $parsed = null;
            if (is_string($raw) && $raw !== '' && $code >= 200 && $code < 300) {
                $json = json_decode($raw, true);
                if (is_array($json)) {
                    $parsed = $this->extractCharacteristicValues($json);
                }
            }
            if ($parsed === null) {
                $err = curl_error($ch);
                Log::warning('census.profile.chunk_failed', [
                    'dguid' => $dguid,
                    'level' => $level,
                    'error' => $err !== '' ? $err : ('HTTP ' . $code),
                    'chars' => isset($chunks[$index]) && is_array($chunks[$index]) ? count($chunks[$index]) : 0,
                ]);
            }
            $results[$index] = $parsed;
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);

        ksort($results);

        return array_values($results);
    }

    /**
     * @param  list<string>  $charIds
     * @return array{counts: array<string, float|int|string|null>, rates: array<string, float>}|null
     */
    protected function fetchProfileChunk(
        string $dguid,
        array $charIds,
        ?float $remainingBudget = null,
        ?string $profileBaseUrl = null,
        string $level = 'da',
        bool $withRates = false
    ): ?array {
        $base = rtrim((string) ($profileBaseUrl ?: config('census.statcan.profile_url')), '/');
        $charKey = implode('+', $charIds);
        // Counts (1) by default — faster. Rates (2) only for small religion pass.
        $statKey = $withRates ? '1+2' : '1';
        $url = $base . '/A5.' . $dguid . '.1.' . $charKey . '.' . $statKey;
        $configured = (int) config('census.statcan.timeout', 45);
        // Cap DA chunk waits so a dead SDMX socket fails over to ADA before proxy 500.
        // 26s covers a normal DF_DA response; a 0-byte hang still falls through to ADA.
        $timeout = $level === 'da'
            ? 26
            : (app()->environment('local')
                ? max(14, min(26, $configured > 0 ? $configured : 26))
                : max(14, min(28, $configured > 0 ? $configured : 28)));
        if ($remainingBudget !== null) {
            $timeout = max($level === 'da' ? 8 : 3, min($timeout, (int) floor($remainingBudget)));
        }
        $timeout = max(3, min($timeout, (int) floor($this->secondsUntilDeadline((float) $timeout))));
        $connectTimeout = app()->environment('local') ? 4 : 8;
        // Local Windows TLS inspection often breaks StatCan; always skip verify in local.
        $verify = app()->environment('local')
            ? false
            : (bool) config('census.statcan.geo_ssl_verify', true);

        try {
            $body = null;
            $lastError = null;

            if (function_exists('curl_init')) {
                $full = $url . '?detail=dataonly&format=jsondata';
                $ch = curl_init($full);
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_HTTPHEADER => [
                        'Accept: application/json',
                        'Accept-Encoding: gzip, deflate',
                        'User-Agent: SerikRealtyCensus/1.0 (+https://serik.ca)',
                    ],
                    CURLOPT_ENCODING => '',
                    CURLOPT_SSL_VERIFYPEER => $verify,
                    CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                ];
                if (defined('CURL_IPRESOLVE_V4')) {
                    $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
                }
                curl_setopt_array($ch, $opts);
                $raw = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                curl_close($ch);
                if ($raw !== false && $code >= 200 && $code < 300) {
                    $body = $raw;
                } else {
                    $lastError = $err !== '' ? $err : ('HTTP ' . $code);
                }
            } else {
                $response = Http::timeout($timeout)
                    ->acceptJson()
                    ->get($url, [
                        'detail' => 'dataonly',
                        'format' => 'jsondata',
                    ]);
                if ($response->successful()) {
                    $body = $response->body();
                } else {
                    $lastError = 'HTTP ' . $response->status();
                }
            }

            if ($body === null) {
                Log::warning('census.profile.chunk_failed', [
                    'dguid' => $dguid,
                    'level' => $level,
                    'error' => $lastError,
                    'chars' => count($charIds),
                ]);

                return null;
            }

            $json = json_decode($body, true);
            if (! is_array($json)) {
                Log::warning('census.profile.bad_json', ['dguid' => $dguid, 'level' => $level]);

                return null;
            }

            return $this->extractCharacteristicValues($json);
        } catch (Throwable $e) {
            Log::warning('census.profile.chunk_exception', [
                'dguid' => $dguid,
                'level' => $level,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array{counts: array<string, float|int|string|null>, rates: array<string, float>}
     */
    protected function extractCharacteristicValues(array $json): array
    {
        $structure = $json['data']['structures'][0] ?? $json['data']['structure'] ?? [];
        $seriesDims = $structure['dimensions']['series'] ?? [];
        if (! is_array($seriesDims) || $seriesDims === []) {
            return ['counts' => [], 'rates' => []];
        }

        $dimIds = [];
        $idByIndex = [];
        foreach ($seriesDims as $pos => $dim) {
            $dimIds[$pos] = (string) ($dim['id'] ?? '');
            foreach (($dim['values'] ?? []) as $idx => $v) {
                $idByIndex[$pos][(int) $idx] = (string) ($v['id'] ?? '');
            }
        }

        $charPos = array_search('CHARACTERISTIC', $dimIds, true);
        $statPos = array_search('STATISTIC', $dimIds, true);
        $genderPos = array_search('GENDER', $dimIds, true);
        if ($charPos === false) {
            return ['counts' => [], 'rates' => []];
        }

        $series = $json['data']['dataSets'][0]['series'] ?? [];
        $counts = [];
        $rates = [];

        foreach ($series as $key => $obs) {
            $parts = explode(':', (string) $key);
            if (! isset($parts[$charPos])) {
                continue;
            }

            if ($genderPos !== false && isset($parts[$genderPos])) {
                $genderId = $idByIndex[$genderPos][(int) $parts[$genderPos]] ?? '';
                if ($genderId !== '' && $genderId !== '1') {
                    continue;
                }
            }

            $charId = $idByIndex[$charPos][(int) $parts[$charPos]] ?? '';
            if ($charId === '') {
                continue;
            }

            $val = $obs['observations']['0'][0] ?? null;
            $statId = '1';
            if ($statPos !== false && isset($parts[$statPos])) {
                $statId = $idByIndex[$statPos][(int) $parts[$statPos]] ?? '1';
            }

            if ($statId === '2') {
                if (is_numeric($val)) {
                    $rates[$charId] = (float) $val;
                }
                continue;
            }

            // Default / statistic 1 = counts
            if ($statId === '' || $statId === '1') {
                $counts[$charId] = $val;
            }
        }

        return ['counts' => $counts, 'rates' => $rates];
    }

    /**
     * @param  array<string, float|int|string|null>  $values
     * @return array<int, array<string, mixed>>
     */
    public function calculateMetrics(array $values): array
    {
        $c = config('census.characteristics', []);

        $population = $this->num($values, $c['population_2021'] ?? '1');
        $averageAge = $this->num($values, $c['average_age'] ?? '39');
        $medianAge = $this->num($values, $c['median_age'] ?? '40');
        $hhSize = $this->num($values, $c['average_household_size'] ?? '56');
        $avgIncome = $this->num($values, $c['average_household_income'] ?? '238');
        $medianIncome = $this->num($values, $c['median_household_income'] ?? '229');

        $tenureTotal = $this->num($values, $c['tenure_total'] ?? '1400');
        $renter = $this->num($values, $c['renter'] ?? '1402');
        $rentersPct = $this->pct($renter, $tenureTotal);

        $immTotal = $this->num($values, $c['immigrant_status_total'] ?? '1513');
        $immigrants = $this->num($values, $c['immigrants'] ?? '1515');
        $immigrantsPct = $this->pct($immigrants, $immTotal);

        $condoTotal = $this->num($values, $c['condo_total'] ?? '1404');
        $condo = $this->num($values, $c['condominium'] ?? '1405');
        $condosPct = $this->pct($condo, $condoTotal);

        $eduTotal = $this->num($values, $c['education_25_64_total'] ?? '2014');
        $college = $this->num($values, $c['college_cegep'] ?? '2022');
        $uniBelow = $this->num($values, $c['university_below_bachelor'] ?? '2023');
        $bachelorsPlus = $this->num($values, $c['bachelors_or_higher'] ?? '2024');
        $collegeUni = null;
        if ($eduTotal !== null && $eduTotal > 0) {
            $num = ($college ?? 0) + ($uniBelow ?? 0) + ($bachelorsPlus ?? 0);
            // Only compute when at least one education component exists.
            if ($college !== null || $uniBelow !== null || $bachelorsPlus !== null) {
                $collegeUni = round(($num / $eduTotal) * 100, 1);
            }
        }

        $avgHome = $this->num($values, $c['average_dwelling_value'] ?? '1475');
        $medianHome = $this->num($values, $c['median_dwelling_value'] ?? '1474');

        $lowIncomePct = $this->num($values, $c['lim_at_prevalence'] ?? '331');
        if ($lowIncomePct === null) {
            $lowIncomePct = $this->pct(
                $this->num($values, $c['lim_at_in_low_income'] ?? '326'),
                $this->num($values, $c['lim_at_total'] ?? '321')
            );
        }

        $lfTotal = $this->num($values, $c['labour_force_total_15'] ?? '2223');
        $notInLf = $this->num($values, $c['not_in_labour_force'] ?? '2227');
        $notInLfPct = $this->pct($notInLf, $lfTotal);

        $maritalTotal = $this->num($values, $c['marital_status_total_15'] ?? '58');
        $neverMarried = $this->num($values, $c['never_married_not_common_law'] ?? '67');
        $singlePct = $this->pct($neverMarried, $maritalTotal);

        $hhTypeTotal = $this->num($values, $c['household_type_total'] ?? '100');
        $coupleWithChildren = $this->num($values, $c['couple_with_children'] ?? '103');
        $oneParent = $this->num($values, $c['one_parent_family_households'] ?? '105');
        $hhWithChildrenPct = null;
        if ($hhTypeTotal !== null && $hhTypeTotal > 0 && ($coupleWithChildren !== null || $oneParent !== null)) {
            $hhWithChildrenPct = round(((($coupleWithChildren ?? 0) + ($oneParent ?? 0)) / $hhTypeTotal) * 100, 1);
        }

        // Age label: prefer Average Age when characteristic 39 is present.
        $ageLabel = 'Average Age';
        $ageValue = $averageAge;
        if ($ageValue === null && $medianAge !== null) {
            $ageLabel = 'Median Age';
            $ageValue = $medianAge;
        }

        $incomeLabel = 'Average Household Income';
        $incomeValue = $avgIncome;
        if ($incomeValue === null && $medianIncome !== null) {
            $incomeLabel = 'Median Household Income';
            $incomeValue = $medianIncome;
        }

        $homeLabel = 'Average Home Value';
        $homeValue = $avgHome;
        if ($homeValue === null && $medianHome !== null) {
            $homeLabel = 'Median Home Value';
            $homeValue = $medianHome;
        }

        return [
            $this->metric('population_2021', 'Population 2021', $population, 'integer'),
            $this->metric('average_age', $ageLabel, $ageValue, 'decimal1'),
            $this->metric('household_average_size', 'Household Average Size', $hhSize, 'decimal1'),
            $this->metric('average_household_income', $incomeLabel, $incomeValue, 'currency'),
            $this->metric('renters', 'Renters', $rentersPct, 'percent'),
            $this->metric('immigrants', 'Immigrants', $immigrantsPct, 'percent'),
            $this->metric('condos', 'Condos', $condosPct, 'percent'),
            $this->metric('college_university', 'College/University Education', $collegeUni, 'percent'),
            $this->metric('average_home_value', $homeLabel, $homeValue, 'currency'),
            $this->metric('low_income', 'Low Income', $lowIncomePct, 'percent'),
            $this->metric('not_in_labour_force', 'Not in Labour Force', $notInLfPct, 'percent'),
            $this->metric('single', 'Single', $singlePct, 'percent'),
            $this->metric('households_with_children', 'Households with Children', $hhWithChildrenPct, 'percent'),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function collectChartCharacteristicIds(): array
    {
        $ids = [];
        foreach ($this->collectChartIdGroups() as $group) {
            foreach ($group as $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * One ID list per chart definition (keeps each tab fetchable as a unit).
     *
     * @return array<int, list<string>>
     */
    protected function collectChartIdGroups(): array
    {
        $groups = [];
        foreach (config('census.charts', []) as $chart) {
            $ids = [];
            if (! empty($chart['universe_id'])) {
                $ids[] = (string) $chart['universe_id'];
            }
            if (! empty($chart['slices']) && is_array($chart['slices'])) {
                foreach ($chart['slices'] as $slice) {
                    foreach (($slice['ids'] ?? []) as $id) {
                        $ids[] = (string) $id;
                    }
                }
            }
            if (! empty($chart['items']) && is_array($chart['items'])) {
                foreach ($chart['items'] as $item) {
                    if (! empty($item['id'])) {
                        $ids[] = (string) $item['id'];
                    }
                    foreach (($item['ids'] ?? []) as $id) {
                        $ids[] = (string) $id;
                    }
                }
            }
            $ids = array_values(array_unique(array_filter($ids)));
            if ($ids !== []) {
                $groups[] = $ids;
            }
        }

        return $groups;
    }

    /**
     * Build pie-chart datasets for the neighbourhood demographics UI.
     *
     * @param  array<string, float|int|string|null>  $values  Counts
     * @param  array<string, float>  $rates  Official StatCan rates (statistic=2)
     * @return array<int, array<string, mixed>>
     */
    public function buildCharts(array $values, array $rates = []): array
    {
        $colors = array_values(config('census.chart_colors', []));
        $charts = [];

        foreach (config('census.charts', []) as $key => $def) {
            $slices = $this->resolveChartSlices($def, $values);
            if ($slices === []) {
                continue;
            }

            $sliceSum = (float) array_sum(array_column($slices, 'value'));
            $universe = null;
            if (! empty($def['universe_id'])) {
                $universe = $this->num($values, (string) $def['universe_id']);
            }
            // Official StatCan total when it is a true parent of the slices; otherwise
            // fall back to the slice sum so percents stay internally consistent.
            $total = ($universe !== null && $universe > 0 && $sliceSum <= ($universe * 1.15))
                ? $universe
                : $sliceSum;
            if ($total <= 0) {
                continue;
            }

            $useOfficialRates = $this->chartHasOfficialRates($def, $rates);
            $outSlices = [];
            foreach ($slices as $i => $slice) {
                $count = (int) round($slice['value']);
                $officialRate = $useOfficialRates ? $this->sliceOfficialRate($def, $slice, $rates) : null;
                // Prefer StatCan rates (HouseSigma-compatible). Else count/universe.
                $pct = $officialRate !== null
                    ? round($officialRate, 1)
                    : round(($slice['value'] / $total) * 100, 1);
                $outSlices[] = [
                    'label' => $slice['label'],
                    'value' => $slice['value'],
                    'count' => $count,
                    'percent' => $pct,
                    'display' => number_format($pct, 1) . '% (' . number_format($count) . ')',
                    'color' => $colors[$i % max(1, count($colors))] ?? '#5B8DEF',
                ];
            }

            if ($useOfficialRates) {
                $rateSum = (float) array_sum(array_column($outSlices, 'percent'));
                if ($rateSum > 0 && ($rateSum < 85 || $rateSum > 115)) {
                    foreach ($outSlices as &$s) {
                        $s['percent'] = round(($s['value'] / $total) * 100, 1);
                        $s['display'] = number_format($s['percent'], 1) . '% (' . number_format($s['count']) . ')';
                    }
                    unset($s);
                }
            }

            $charts[] = [
                'key' => (string) $key,
                'label' => (string) ($def['label'] ?? $key),
                'slices' => $outSlices,
            ];
        }

        return $charts;
    }

    /**
     * @param  array<string, mixed>  $def
     * @param  array<string, float>  $rates
     */
    protected function chartHasOfficialRates(array $def, array $rates): bool
    {
        if ($rates === []) {
            return false;
        }
        $ids = [];
        foreach (($def['items'] ?? []) as $item) {
            if (! empty($item['id'])) {
                $ids[] = (string) $item['id'];
            }
            foreach (($item['ids'] ?? []) as $id) {
                $ids[] = (string) $id;
            }
        }
        foreach (($def['slices'] ?? []) as $slice) {
            foreach (($slice['ids'] ?? []) as $id) {
                $ids[] = (string) $id;
            }
        }
        $unique = array_values(array_unique($ids));
        if ($unique === []) {
            return false;
        }
        $hit = 0;
        foreach ($unique as $id) {
            if (isset($rates[$id])) {
                $hit++;
            }
        }

        return $hit >= max(2, (int) floor(count($unique) * 0.5));
    }

    /**
     * @param  array<string, mixed>  $def
     * @param  array{label: string, value: float}  $slice
     * @param  array<string, float>  $rates
     */
    protected function sliceOfficialRate(array $def, array $slice, array $rates): ?float
    {
        $label = (string) ($slice['label'] ?? '');
        foreach (($def['items'] ?? []) as $item) {
            if ((string) ($item['label'] ?? '') !== $label) {
                continue;
            }
            if (! empty($item['id']) && isset($rates[(string) $item['id']])) {
                return (float) $rates[(string) $item['id']];
            }
            $sum = 0.0;
            $any = false;
            foreach (($item['ids'] ?? []) as $id) {
                if (isset($rates[(string) $id])) {
                    $sum += (float) $rates[(string) $id];
                    $any = true;
                }
            }

            return $any ? $sum : null;
        }
        foreach (($def['slices'] ?? []) as $agg) {
            if ((string) ($agg['label'] ?? '') !== $label) {
                continue;
            }
            $sum = 0.0;
            $any = false;
            foreach (($agg['ids'] ?? []) as $id) {
                if (isset($rates[(string) $id])) {
                    $sum += (float) $rates[(string) $id];
                    $any = true;
                }
            }

            return $any ? $sum : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $def
     * @param  array<string, float|int|string|null>  $values
     * @return array<int, array{label: string, value: float}>
     */
    protected function resolveChartSlices(array $def, array $values): array
    {
        $mode = (string) ($def['mode'] ?? 'items');
        $slices = [];

        if ($mode === 'aggregate' && ! empty($def['slices'])) {
            foreach ($def['slices'] as $slice) {
                $sum = 0.0;
                $any = false;
                foreach (($slice['ids'] ?? []) as $id) {
                    $n = $this->num($values, (string) $id);
                    if ($n !== null) {
                        $sum += $n;
                        $any = true;
                    }
                }
                if ($any && $sum > 0) {
                    $slices[] = ['label' => (string) ($slice['label'] ?? ''), 'value' => $sum];
                }
            }

            return $slices;
        }

        foreach (($def['items'] ?? []) as $item) {
            $sum = 0.0;
            $any = false;
            if (! empty($item['id'])) {
                $n = $this->num($values, (string) $item['id']);
                if ($n !== null) {
                    $sum += $n;
                    $any = true;
                }
            }
            foreach (($item['ids'] ?? []) as $id) {
                $n = $this->num($values, (string) $id);
                if ($n !== null) {
                    $sum += $n;
                    $any = true;
                }
            }
            if ($any && $sum > 0) {
                $slices[] = ['label' => (string) ($item['label'] ?? ''), 'value' => $sum];
            }
        }

        if ($mode === 'top_n') {
            usort($slices, fn ($a, $b) => $b['value'] <=> $a['value']);
            $top = max(1, (int) ($def['top'] ?? 10));
            $slices = array_slice($slices, 0, $top);
        }

        return $slices;
    }

    /**
     * Retain a broader snapshot for future charts (by characteristic ID).
     *
     * @param  array<string, float|int|string|null>  $values
     * @return array<string, array<string, float|int|string|null>>
     */
    protected function buildCategorySnapshot(array $values): array
    {
        $ids = array_values(config('census.characteristics', []));
        $snap = [];
        foreach ($ids as $id) {
            if (array_key_exists($id, $values)) {
                $snap[$id] = $values[$id];
            }
        }

        return [
            'characteristic_ids' => $snap,
        ];
    }

    /**
     * @param  array<string, float|int|string|null>  $values
     */
    protected function num(array $values, string $id): ?float
    {
        if (! array_key_exists($id, $values) || $values[$id] === null || $values[$id] === '') {
            return null;
        }

        if (! is_numeric($values[$id])) {
            return null;
        }

        return (float) $values[$id];
    }

    protected function pct(?float $numerator, ?float $denominator): ?float
    {
        if ($numerator === null || $denominator === null || $denominator <= 0) {
            return null;
        }

        return round(($numerator / $denominator) * 100, 1);
    }

    /**
     * @return array<string, mixed>
     */
    protected function metric(string $key, string $label, ?float $value, string $format): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'value' => $value,
            'display' => $this->formatValue($value, $format),
            'format' => $format,
            'available' => $value !== null,
        ];
    }

    protected function formatValue(?float $value, string $format): string
    {
        if ($value === null) {
            return 'N/A';
        }

        return match ($format) {
            'integer' => number_format((int) round($value)),
            'decimal1' => number_format($value, 1),
            'percent' => number_format($value, 1) . '%',
            'currency' => '$' . number_format((int) round($value)),
            default => (string) $value,
        };
    }

    protected function profilePageUrl(string $dguid): string
    {
        $base = (string) config('census.statcan.profile_page_url');

        return $base . '?' . http_build_query([
            'Lang' => 'E',
            'DGUIDlist' => $dguid,
            'GENDERlist' => '1,2,3',
            'STATISTIClist' => '1',
            'HEADERlist' => '0',
        ]);
    }

    protected function httpClient(bool $verify)
    {
        return Http::timeout((int) config('census.statcan.timeout', 45))
            ->withOptions(['verify' => $verify])
            ->withHeaders(['User-Agent' => 'SerikRealtyCensus/1.0 (+https://serik.ca)']);
    }

    protected function isCanadianCoordinate(float $lat, float $lng): bool
    {
        // Rough mainland + territories bounding box.
        return $lat >= 41.0 && $lat <= 84.0 && $lng >= -141.0 && $lng <= -52.0;
    }

    protected function toFloatOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }
        $f = (float) $value;

        return $f == 0.0 ? null : $f;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function errorPayload(string $status, array $extra = []): array
    {
        $messages = [
            self::STATUS_MISSING_ADDRESS => 'Census data unavailable for this property.',
            self::STATUS_GEOCODE_UNAVAILABLE => 'Census data unavailable for this property.',
            self::STATUS_GEOGRAPHY_UNAVAILABLE => 'Census geography unavailable.',
            self::STATUS_CENSUS_UNAVAILABLE => 'Census data temporarily unavailable.',
        ];

        return array_merge([
            'status' => $status,
            'message' => $messages[$status] ?? 'Census data temporarily unavailable.',
            'metrics' => [],
            'source' => 'Statistics Canada — 2021 Census',
        ], $extra);
    }
}
