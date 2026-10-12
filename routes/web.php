<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Database reachability and the live switches; no secret, no provider name.
Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');
