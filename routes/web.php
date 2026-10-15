<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\HealthController;
use App\Modules\Payments\Http\Controllers\ActionRedirectController;
use Illuminate\Support\Facades\Route;

// The admin interface is the only screen ventPay has; a signed-out visit
// goes on from there to the ventSSO sign-in.
Route::get('/', fn () => redirect('/admin'));

// Database reachability and the live switches; no secret, no provider name.
Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');

// A customer's way to their payment challenge (HUMAN-QUEUE #25/#90 (a)):
// ventPay's own short-lived address in place of the provider's, whose query
// string is a capability. Unauthenticated — the customer's browser follows it.
Route::get('/r/{token}', ActionRedirectController::class)
    ->where('token', '[A-Za-z0-9_-]{43}')
    ->middleware('throttle:60,1')
    ->name('payments.action-redirect');
