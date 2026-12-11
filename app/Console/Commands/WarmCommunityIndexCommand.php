<?php

namespace App\Console\Commands;

use App\Jobs\RebuildCommunityIndexJob;
use App\Support\CommunityIndexGate;
use Illuminate\Console\Command;

/**
 * Fill /api/v1/community-index before traffic sees an empty cache.
 * Run once after deploy. The high worker runs the same rebuild on a later miss.
 */
class WarmCommunityIndexCommand extends Command
{
    protected $signature = 'serik:community-index:warm';

    protected $description = 'Build the community index once so the first request is not a cold cache';

    public function handle(): int
    {
        @set_time_limit(0);

        $this->info('Building the community index (same work as '.RebuildCommunityIndexJob::class.' on the high queue)...');
        $rows = CommunityIndexGate::rebuild();
        $stored = CommunityIndexGate::hasFreshCopy();

        if (! $stored) {
            $this->error('Community index was not stored. See [community-index] build failed in laravel.log.');

            return self::FAILURE;
        }

        $this->info('Community index warmed: '.count($rows).' communities.');

        return self::SUCCESS;
    }
}
