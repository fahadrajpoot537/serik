<?php

namespace App\Support;

use Botble\RealEstate\Models\Property;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Write re_properties by ListingKey when external_id is not unique.
 *
 * MySQL upsert() inserts a second row unless a unique index exists. Live only
 * has idx_external_id. This locks one listing at a time, updates the keeper
 * row when any copy already exists, and inserts only when none does.
 * Duplicate rows are left in place.
 */
final class PropertyExternalIdGate
{
    /** @var array<string, Lock> */
    private static array $cacheLocks = [];

    public static function normalize(string $externalId): string
    {
        return strtoupper(trim($externalId));
    }

    public static function keeperId(string $externalId): ?int
    {
        $externalId = self::normalize($externalId);
        if ($externalId === '') {
            return null;
        }

        $id = DB::table('re_properties')
            ->where('external_id', $externalId)
            ->orderByRaw('(latitude IS NOT NULL AND latitude <> 0) DESC')
            ->orderByDesc('updated_at')
            ->orderBy('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * One keeper row per ListingKey. Other copies are ignored, not removed.
     *
     * @param  list<string>  $externalIds
     * @return Collection<string, object>
     */
    public static function keeperRows(array $externalIds): Collection
    {
        $keys = [];
        foreach ($externalIds as $externalId) {
            $key = self::normalize((string) $externalId);
            if ($key !== '') {
                $keys[$key] = $key;
            }
        }

        if ($keys === []) {
            return collect();
        }

        $grouped = DB::table('re_properties')
            ->whereIn('external_id', array_values($keys))
            ->get()
            ->groupBy(static fn (object $row): string => self::normalize((string) $row->external_id));

        $keepers = [];
        foreach ($grouped as $key => $group) {
            $keepers[$key] = $group->sort(static function (object $a, object $b): int {
                $aLat = ((float) ($a->latitude ?? 0)) != 0.0 ? 1 : 0;
                $bLat = ((float) ($b->latitude ?? 0)) != 0.0 ? 1 : 0;
                if ($aLat !== $bLat) {
                    return $bLat <=> $aLat;
                }

                $updated = strcmp((string) ($b->updated_at ?? ''), (string) ($a->updated_at ?? ''));
                if ($updated !== 0) {
                    return $updated;
                }

                return ((int) $a->id) <=> ((int) $b->id);
            })->first();
        }

        return collect($keepers);
    }

    public static function findOrNew(string $externalId): Property
    {
        $externalId = self::normalize($externalId);
        $id = self::keeperId($externalId);
        if ($id !== null) {
            $found = Property::query()->find($id);
            if ($found instanceof Property) {
                return $found;
            }
        }

        return new Property(['external_id' => $externalId]);
    }

    /**
     * Same result as firstOrCreate, but the check and the insert share a lock
     * so two workers cannot both insert.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function firstOrCreate(string $externalId, array $attributes): Property
    {
        $externalId = self::normalize($externalId);
        self::assertKey($externalId);
        self::lock($externalId);
        try {
            $property = self::findOrNew($externalId);
            if ($property->exists) {
                return $property;
            }

            $property->forceFill(array_merge($attributes, ['external_id' => $externalId]));
            $property->save();

            return $property;
        } finally {
            self::unlock($externalId);
        }
    }

    /**
     * Insert $insert when no row exists. Otherwise update the keeper with $update
     * and leave every other copy untouched.
     *
     * @param  array<string, mixed>  $insert
     * @param  array<string, mixed>  $update
     */
    public static function updateOrInsert(string $externalId, array $insert, array $update): int
    {
        $externalId = self::normalize($externalId);
        self::assertKey($externalId);
        self::lock($externalId);
        try {
            $id = self::keeperId($externalId);
            if ($id !== null) {
                unset($update['id'], $update['external_id']);
                if ($update !== []) {
                    DB::table('re_properties')->where('id', $id)->update($update);
                }

                return $id;
            }

            unset($insert['id']);
            $insert['external_id'] = $externalId;

            return (int) DB::table('re_properties')->insertGetId($insert);
        } finally {
            self::unlock($externalId);
        }
    }

    public static function lock(string $externalId): void
    {
        $externalId = self::normalize($externalId);
        self::assertKey($externalId);
        $name = self::lockName($externalId);

        if (self::usesDatabaseLock()) {
            $seconds = max(1, (int) config('serik.property_external_id_lock_seconds', 20));
            // The timeout is an integer literal. MySQL 8 rejects a bound string
            // for GET_LOCK's second argument when prepares are not emulated.
            $row = DB::selectOne('SELECT GET_LOCK(?, ' . $seconds . ') AS acquired', [$name]);
            if ((int) ($row->acquired ?? 0) !== 1) {
                throw new RuntimeException('Timed out waiting to write listing ' . $externalId);
            }

            return;
        }

        $lock = Cache::lock($name, 30);
        if (! $lock->get()) {
            throw new RuntimeException('Timed out waiting to write listing ' . $externalId);
        }

        self::$cacheLocks[$name] = $lock;
    }

    public static function unlock(string $externalId): void
    {
        $name = self::lockName(self::normalize($externalId));

        if (self::usesDatabaseLock()) {
            try {
                DB::selectOne('SELECT RELEASE_LOCK(?)', [$name]);
            } catch (Throwable) {
                // The connection is gone. MySQL releases the lock with it.
            }

            return;
        }

        $lock = self::$cacheLocks[$name] ?? null;
        if ($lock !== null) {
            $lock->release();
            unset(self::$cacheLocks[$name]);
        }
    }

    public static function usesDatabaseLock(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    public static function lockName(string $externalId): string
    {
        return 'serik:p:' . md5(self::normalize($externalId));
    }

    private static function assertKey(string $externalId): void
    {
        if ($externalId === '') {
            throw new InvalidArgumentException('external_id is empty');
        }
    }
}
