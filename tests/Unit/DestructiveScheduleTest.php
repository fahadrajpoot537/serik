<?php

namespace Tests\Unit;

use App\Support\SerikDestructiveSchedule;
use App\Support\SerikReconcilePolicy;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class DestructiveScheduleTest extends TestCase
{
    public function test_account_purge_and_audit_prune_stay_off_until_their_flags_are_on(): void
    {
        config([
            'serik.scheduler.purge_expired_accounts' => false,
            'serik.scheduler.prune_audit_history' => false,
        ]);

        $schedule = new Schedule();
        $purge = $schedule->command('cms:accounts:purge-expired')->dailyAt('01:00');
        $prune = $schedule->command('model:prune --model="Botble\\AuditLog\\Models\\AuditHistory"')->dailyAt('00:30');
        $renew = $schedule->command('cms:properties:renew')->dailyAt('23:30');

        SerikDestructiveSchedule::guard($schedule);

        $this->assertFalse($purge->filtersPass($this->app));
        $this->assertFalse($prune->filtersPass($this->app));
        $this->assertTrue($renew->filtersPass($this->app));

        config([
            'serik.scheduler.purge_expired_accounts' => true,
            'serik.scheduler.prune_audit_history' => true,
        ]);

        $this->assertTrue($purge->filtersPass($this->app));
        $this->assertTrue($prune->filtersPass($this->app));
    }

    public function test_reconcile_deletes_and_coordinate_resets_stay_off_by_default(): void
    {
        config([
            'serik.scheduler.reconcile_delete_duplicates' => false,
            'serik.scheduler.reconcile_reset_coordinates' => false,
        ]);

        $this->assertFalse(SerikReconcilePolicy::deleteDuplicates(false));
        $this->assertFalse(SerikReconcilePolicy::resetCoordinates(false, true));
        $this->assertFalse(SerikReconcilePolicy::deleteDuplicates(true));

        config([
            'serik.scheduler.reconcile_delete_duplicates' => true,
            'serik.scheduler.reconcile_reset_coordinates' => true,
        ]);

        $this->assertTrue(SerikReconcilePolicy::deleteDuplicates(false));
        $this->assertFalse(SerikReconcilePolicy::deleteDuplicates(true));
        $this->assertTrue(SerikReconcilePolicy::resetCoordinates(false, true));
        $this->assertFalse(SerikReconcilePolicy::resetCoordinates(false, false));
        $this->assertFalse(SerikReconcilePolicy::resetCoordinates(true, true));
    }
}
