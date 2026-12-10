<?php

namespace App\Support;

/**
 * Caps AMP HTTP calls while a listing-history or price-change refresh runs
 * off the web request. The web request itself does not call AMP.
 */
final class AmpRequestBudget
{
    private static bool $short = false;

    public static function useShort(): void
    {
        self::$short = true;
    }

    public static function reset(): void
    {
        self::$short = false;
    }

    public static function timeout(int $timeout): int
    {
        if (! self::$short) {
            return $timeout;
        }

        return min(max(1, $timeout), 3);
    }

    public static function attempts(int $attempts): int
    {
        if (! self::$short) {
            return max(1, $attempts);
        }

        return 1;
    }
}
