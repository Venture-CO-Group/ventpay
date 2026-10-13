<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

// The admin interface is the only screen ventPay has; a signed-out visit
// goes on from there to the ventSSO sign-in.
Route::get('/', fn () => redirect('/admin'));

// Database reachability and the live switches; no secret, no provider name.
Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');
