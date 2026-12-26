<?php

declare(strict_types=1);

use App\Modules\Platform\Http\Controllers\ChangelogController;
use App\Modules\Platform\Http\Controllers\PublicTermsController;
use Illuminate\Support\Facades\Route;

// The public ÁSZF pages (owner decision, 2026-10-28, HUMAN-QUEUE #113).
// Outside the `web` group on purpose: no session, no CSRF cookie — a public
// legal text sets no cookie at all. Versions are `major.minor`; the Vemoa
// annex is registered first so `vemoa` is never read as a version.
Route::middleware('throttle:120,1')->group(function (): void {
    Route::get('/aszf/vemoa', PublicTermsController::class)->defaults('document', 'aszf-vemoa')->name('legal.aszf-vemoa');
    Route::get('/aszf/vemoa/{version}', PublicTermsController::class)->defaults('document', 'aszf-vemoa')
        ->where('version', '[0-9]{1,3}\.[0-9]{1,3}')->name('legal.aszf-vemoa.version');
    Route::get('/aszf', PublicTermsController::class)->defaults('document', 'aszf')->name('legal.aszf');
    Route::get('/aszf/{version}', PublicTermsController::class)->defaults('document', 'aszf')
        ->where('version', '[0-9]{1,3}\.[0-9]{1,3}')->name('legal.aszf.version');
});

// ventPay's public release notes, read hourly by ventHub (the family's
// changelog-feed contract, 2026-12-25). Public product content, cookie-free
// like the pages above, and under the same ceiling.
Route::middleware('throttle:120,1')->get('/changelog.json', ChangelogController::class)->name('changelog');
