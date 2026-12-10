<?php

namespace App\Support;

/**
 * Keeps /api/v1/map-properties GeoJSON small.
 * Pins use geometry coordinates. List cards read the remaining properties.
 *
 * SERIK_MAP_FEATURE_CAP is the maximum pins returned at any zoom. Default 2500.
 */
final class MapFeaturePayload
{
    public static function limitForZoom(int $zoom): int
    {
        $cap = self::configuredCap();
        $tier = match (true) {
            $zoom <= 8 => 1200,
            $zoom <= 10 => 2500,
            $zoom <= 12 => 4000,
            default => 5500,
        };

        return min($tier, $cap);
    }

    public static function configuredCap(): int
    {
        $fromEnv = getenv('SERIK_MAP_FEATURE_CAP');
        if (is_string($fromEnv) && is_numeric($fromEnv)) {
            return max(100, (int) $fromEnv);
        }

        try {
            if (function_exists('app') && app()->bound('config')) {
                return max(100, (int) config('serik.map_feature_cap', 2500));
            }
        } catch (\Throwable) {
        }

        return 2500;
    }

    public static function roundCoord(float $value): float
    {
        return round($value, 5);
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function slim(array $properties): array
    {
        unset($properties['latitude'], $properties['longitude'], $properties['lat'], $properties['lng']);

        if (! isset($properties['image']) || $properties['image'] === '' || $properties['image'] === null) {
            unset($properties['image']);
        }

        return $properties;
    }
}
