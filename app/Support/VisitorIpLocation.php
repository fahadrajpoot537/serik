<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class VisitorIpLocation
{
    /**
     * @return array{lat: float, lng: float, city: string, source: string, accuracy: string}|null
     */
    public static function resolveFromIp(string $ip): ?array
    {
        $ip = trim($ip);

        if ($ip === '' || in_array($ip, ['127.0.0.1', '::1'], true)) {
            return null;
        }

        return Cache::remember(self::cacheKey($ip), 1800, function () use ($ip) {
            return self::lookup($ip);
        });
    }

    /**
     * @return array{lat: float, lng: float, city: string, country: string, source: string, accuracy: string, in_ontario: bool}|null
     */
    private static function lookup(string $ip): ?array
    {
        try {
            $response = Http::timeout(2)->get('http://ip-api.com/json/' . $ip, [
                'fields' => 'status,lat,lon,city,regionName,countryCode',
            ]);

            if ($response->successful() && $response->json('status') === 'success') {
                $payload = self::payload(
                    (float) $response->json('lat'),
                    (float) $response->json('lon'),
                    (string) $response->json('city'),
                    (string) $response->json('regionName'),
                    (string) $response->json('countryCode')
                );
                if ($payload !== null) {
                    return $payload;
                }
            }
        } catch (\Throwable) {
            // try next provider
        }

        try {
            $response = Http::timeout(2)->get('https://ipapi.co/' . $ip . '/json/');

            if ($response->successful()) {
                return self::payload(
                    (float) $response->json('latitude'),
                    (float) $response->json('longitude'),
                    (string) $response->json('city'),
                    (string) $response->json('region'),
                    (string) $response->json('country_code')
                );
            }
        } catch (\Throwable) {
            // fall through
        }

        return null;
    }

    /**
     * @return array{lat: float, lng: float, city: string, country: string, source: string, accuracy: string, in_ontario: bool}|null
     */
    private static function payload(float $lat, float $lng, string $city, string $region, string $country): ?array
    {
        if ($lat === 0.0 && $lng === 0.0) {
            return null;
        }

        $country = strtoupper($country);
        $inOntario = $country === 'CA' && (
            stripos($region, 'ontario') !== false
            || ($lat >= 41.6 && $lat <= 56.9 && $lng >= -95.2 && $lng <= -74.0)
        );

        return [
            'lat' => round($lat, 6),
            'lng' => round($lng, 6),
            'city' => trim($city),
            'country' => $country !== '' ? $country : 'CA',
            'source' => 'ip',
            'accuracy' => 'ip',
            'in_ontario' => $inOntario,
        ];
    }

    private static function cacheKey(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            $network = ($parts[0] ?? '0') . '.' . ($parts[1] ?? '0') . '.' . ($parts[2] ?? '0') . '.0';

            return 'serik_visitor_ip_loc_v3_' . md5($network);
        }

        return 'serik_visitor_ip_loc_v3_' . md5(substr($ip, 0, 19));
    }

    public static function defaultPayload(): array
    {
        return [
            'lat' => 43.6532,
            'lng' => -79.3832,
            'city' => 'Toronto',
            'source' => 'default',
            'accuracy' => 'city',
        ];
    }
}
