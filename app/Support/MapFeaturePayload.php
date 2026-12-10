<?php

namespace App\Support;

/**
 * Keeps /api/v1/map-properties GeoJSON small.
 * Pins use geometry coordinates. List cards read the remaining properties.
 */
final class MapFeaturePayload
{
    public static function limitForZoom(int $zoom): int
    {
        return match (true) {
            $zoom <= 8 => 800,
            $zoom <= 10 => 1200,
            $zoom <= 12 => 2000,
            default => 3000,
        };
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
