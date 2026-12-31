<?php

namespace App\Services\Census;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Census 2021 figures do not change. Keep DA/ADA/CSD profiles and
 * location-to-area lookups in MySQL so a cache clear does not send the
 * next property view back to Statistics Canada.
 */
class CensusDurableStore
{
    private static ?bool $ready = null;

    public function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            self::$ready = Schema::hasTable('serik_census_profiles')
                && Schema::hasTable('serik_census_points')
                && Schema::hasTable('serik_census_geocodes');
        } catch (Throwable) {
            self::$ready = false;
        }

        return self::$ready;
    }

    public static function pointKey(string $level, float $lat, float $lng): string
    {
        return strtolower($level) . ':' . round($lat, 5) . ':' . round($lng, 5);
    }

    /**
     * @return array{dguid: string, geo_id?: string, dauid?: string, pruid?: string}|null
     */
    public function getPoint(string $level, float $lat, float $lng): ?array
    {
        if (! $this->ready()) {
            return null;
        }

        try {
            $row = DB::table('serik_census_points')
                ->where('point_key', self::pointKey($level, $lat, $lng))
                ->first();
        } catch (Throwable) {
            return null;
        }

        if (! $row || trim((string) $row->dguid) === '') {
            return null;
        }

        $geoId = trim((string) ($row->geo_id ?? ''));
        $out = [
            'dguid' => (string) $row->dguid,
            'pruid' => (string) ($row->pruid ?? ''),
        ];
        if (strtolower($level) === 'da') {
            $out['dauid'] = $geoId;
        } else {
            $out['geo_id'] = $geoId;
        }

        return $out;
    }

    /**
     * @param  array{dguid?: string, dauid?: string, geo_id?: string, pruid?: string}  $geo
     */
    public function putPoint(string $level, float $lat, float $lng, array $geo): void
    {
        $dguid = trim((string) ($geo['dguid'] ?? ''));
        if (! $this->ready() || $dguid === '') {
            return;
        }

        $geoId = trim((string) ($geo['dauid'] ?? $geo['geo_id'] ?? ''));

        try {
            DB::table('serik_census_points')->updateOrInsert(
                ['point_key' => self::pointKey($level, $lat, $lng)],
                [
                    'level' => strtolower($level),
                    'geo_id' => $geoId !== '' ? $geoId : null,
                    'dguid' => $dguid,
                    'pruid' => trim((string) ($geo['pruid'] ?? '')) ?: null,
                    'updated_at' => now(),
                ]
            );
        } catch (Throwable) {
            // Durable store is optional. A write miss must not hide census cards.
        }
    }

    /**
     * @return array{values: array<string, mixed>, rates?: array<string, float>}|null
     */
    public function getProfile(string $dguid): ?array
    {
        if (! $this->ready() || $dguid === '') {
            return null;
        }

        try {
            $row = DB::table('serik_census_profiles')->where('dguid', $dguid)->first();
        } catch (Throwable) {
            return null;
        }

        if (! $row || empty($row->payload)) {
            return null;
        }

        $decoded = json_decode((string) $row->payload, true);

        return is_array($decoded) && isset($decoded['values']) && is_array($decoded['values'])
            ? $decoded
            : null;
    }

    /**
     * @param  array{values: array<string, mixed>, rates?: array<string, float>}  $profile
     */
    public function putProfile(string $dguid, string $level, array $profile): void
    {
        if (! $this->ready() || $dguid === '' || ! isset($profile['values']) || ! is_array($profile['values'])) {
            return;
        }

        try {
            DB::table('serik_census_profiles')->updateOrInsert(
                ['dguid' => $dguid],
                [
                    'level' => strtolower($level) ?: 'da',
                    'payload' => json_encode($profile, JSON_UNESCAPED_SLASHES),
                    'fetched_at' => now(),
                ]
            );
        } catch (Throwable) {
            //
        }
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    public function getGeocode(string $address): ?array
    {
        if (! $this->ready() || $address === '') {
            return null;
        }

        try {
            $row = DB::table('serik_census_geocodes')
                ->where('address_hash', md5(mb_strtolower($address)))
                ->first();
        } catch (Throwable) {
            return null;
        }

        if (! $row) {
            return null;
        }

        return ['lat' => (float) $row->lat, 'lng' => (float) $row->lng];
    }

    public function putGeocode(string $address, float $lat, float $lng): void
    {
        if (! $this->ready() || $address === '') {
            return;
        }

        try {
            DB::table('serik_census_geocodes')->updateOrInsert(
                ['address_hash' => md5(mb_strtolower($address))],
                [
                    'lat' => $lat,
                    'lng' => $lng,
                    'updated_at' => now(),
                ]
            );
        } catch (Throwable) {
            //
        }
    }
}
