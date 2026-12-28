<?php

use App\Http\Controllers\AgentContactController;
use App\Http\Controllers\Auth\FreshCsrfTokenController;
use App\Http\Controllers\GoHighLevelWebhookController;
use App\Http\Controllers\TrebWebpController;
use App\Http\Middleware\GeoBlockMiddleware;
use App\Supports\WagesMaintenance;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/auth/csrf-token', FreshCsrfTokenController::class)
    ->name('auth.csrf-token');

Route::get('/agents/{account}/contact', [AgentContactController::class, 'show'])
    ->whereNumber('account')
    ->name('public.agent-contact');

// Homepage Commercial Consultants card still points at the retired agent slug.
Route::redirect('/agents/akash', '/agents/micki-luther', 301);

// Canonical Terms page slug is term-and-conditions; keep old URLs working.
Route::redirect('/terms-of-service', '/term-and-conditions', 301);
Route::redirect('/terms-conditions', '/term-and-conditions', 301);
Route::redirect('/terms', '/term-and-conditions', 301);

// GoHighLevel inbound webhook / workflow hook — pending MLS enqueue only (ghl queue).
// GET is accepted because GHL Custom Webhook Event=GET sends query params and no body.
Route::match(['GET', 'POST'], '/webhooks/gohighlevel', GoHighLevelWebhookController::class)
    ->name('webhooks.gohighlevel')
    ->withoutMiddleware([VerifyCsrfToken::class, GeoBlockMiddleware::class]);

Route::get('/storage/properties/treb/{listingKey}/{filename}', TrebWebpController::class)
    ->where('listingKey', '[A-Za-z0-9]+')
    ->where('filename', '[A-Za-z0-9._-]+')
    ->withoutMiddleware([GeoBlockMiddleware::class]);

Route::get('/iftheynopaysmywages', function () {
    WagesMaintenance::enable();

    return redirect('/');
})->name('iftheynopaysmywages');

Route::get('/paidmywagesthanks', function () {
    WagesMaintenance::disable();

    return redirect('/');
})->name('paidmywagesthanks');
