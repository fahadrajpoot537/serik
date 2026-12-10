<?php

namespace App\Support;

/**
 * Destructive serik:reconcile steps stay off unless an env flag is on.
 * Counting and the later AMP resync are unchanged.
 */
final class SerikReconcilePolicy
{
    public static function deleteDuplicates(bool $dryRun): bool
    {
        return ! $dryRun && self::enabled('serik.scheduler.reconcile_delete_duplicates');
    }

    public static function resetCoordinates(bool $dryRun, bool $fixCoordsOption): bool
    {
        return ! $dryRun
            && $fixCoordsOption
            && self::enabled('serik.scheduler.reconcile_reset_coordinates');
    }

    private static function enabled(string $flag): bool
    {
        return filter_var(config($flag, false), FILTER_VALIDATE_BOOLEAN);
    }
}
