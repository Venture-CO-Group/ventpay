<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\HealthController;
use App\Modules\Admin\Http\Controllers\LivenessController;
use Illuminate\Support\Facades\Route;

// The family's health format (application/health+json, read by ventHub).
// Outside the `web` group on purpose: no session, no cookie.
//
// `/up`: liveness only — the edge's blue/green check and the container
// healthcheck. It asks no dependency; a dying database must not make the edge
// pull a colour that could otherwise drain its requests.
Route::get('/up', LivenessController::class)->name('up');

// `/health`: the dependency verdict. No throttle: the verdict is cached for
// ten seconds, so a flood reaches no dependency — and a rate limiter on
// Redis would turn "Redis is down" into a 500 instead of saying so.
Route::get('/health', HealthController::class)->name('health');
