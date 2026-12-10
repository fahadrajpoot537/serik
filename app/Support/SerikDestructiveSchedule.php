<?php

namespace App\Support;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * App-level gate for destructive tasks whose schedule is registered in platform/.
 *
 * The platform providers still register the events. This adds a when() filter
 * after those providers run, so the commands stay on the schedule and do nothing
 * until the matching env flag is turned on.
 */
final class SerikDestructiveSchedule
{
    public static function guard(Schedule $schedule): void
    {
        foreach ($schedule->events() as $event) {
            $flag = self::flagForEvent($event);
            if ($flag === null) {
                continue;
            }

            $event->when(static function () use ($flag): bool {
                return self::enabled($flag);
            });
        }
    }

    public static function enabled(string $flag): bool
    {
        return filter_var(config($flag, false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function flagForEvent(Event $event): ?string
    {
        $command = (string) ($event->command ?? '');
        $description = (string) ($event->description ?? '');
        $haystack = $command . ' ' . $description;

        if (str_contains($haystack, 'cms:accounts:purge-expired')) {
            return 'serik.scheduler.purge_expired_accounts';
        }

        if (str_contains($haystack, 'model:prune') && str_contains($haystack, 'AuditHistory')) {
            return 'serik.scheduler.prune_audit_history';
        }

        return null;
    }
}
