<?php

namespace App\Support;

/**
 * Etobicoke (and the other former cities) are Meili `city` values such as
 * "Toronto W01". A healthy Meili total should stay close to the MySQL count.
 * A missing Meili total, or one below the ratio, means the index is down or behind.
 */
final class DistrictMeiliCount
{
    public static function agrees(?int $meiliTotal, int $mysqlTotal, ?float $minRatio = null): bool
    {
        if ($meiliTotal === null) {
            return false;
        }

        if ($mysqlTotal <= 0) {
            return $meiliTotal === 0;
        }

        $minRatio ??= self::configuredRatio();
        if ($minRatio <= 0 || $minRatio > 1) {
            $minRatio = 0.95;
        }

        return $meiliTotal >= (int) floor($mysqlTotal * $minRatio);
    }

    public static function configuredRatio(): float
    {
        try {
            if (function_exists('app') && app()->bound('config')) {
                return (float) config('serik.district_meili_min_ratio', 0.95);
            }
        } catch (\Throwable) {
        }

        $fromEnv = getenv('SERIK_DISTRICT_MEILI_MIN_RATIO');
        if (is_string($fromEnv) && is_numeric($fromEnv)) {
            return (float) $fromEnv;
        }

        return 0.95;
    }
}
