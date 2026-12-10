<?php

namespace App\Jobs;

use App\Http\Controllers\OntarioSeoLandingController;
use App\Support\SerikQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Refreshes one Ontario landing after the visitor was already given the stale HTML.
 */
class RebuildOntarioSeoPageJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 90;

    public int $tries = 1;

    public function __construct(public string $seo, public string $queryString = '')
    {
        $this->onQueue(SerikQueue::low());
    }

    public function handle(): void
    {
        $seo = trim($this->seo, '/');
        if ($seo === '' || ! preg_match('/^[a-z0-9\-]+$/i', $seo)) {
            return;
        }

        $lock = Cache::lock('ontario-rebuild-run:' . strtolower($seo), 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $uri = '/ontario/' . $seo;
            if ($this->queryString !== '') {
                $uri .= '?' . $this->queryString;
            }

            $request = Request::create($uri, 'GET');
            $request->attributes->set('ontario_force_rebuild', true);
            app()->instance('request', $request);

            app(OntarioSeoLandingController::class)->show($request, $seo);
        } finally {
            optional($lock)->release();
        }
    }
}
