<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

/*
 * The admin interface (specifikáció 20).
 *
 * SEPARATE FROM `api.php` AND FROM `web.php`, because it is a different
 * contract with different rules. `/v1` is a versioned API that consuming apps
 * depend on and that cannot break; this is a browser surface that can change
 * shape whenever the screens do. Mixing them would make an admin table's
 * column a breaking change for ventStudio.
 *
 * Everything behind `admin.session`: there is no public admin page, not even a
 * landing one. A screen that renders before the identity check is a screen
 * that leaks whatever it renders.
 */
Route::middleware(['web', 'admin.session'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function (): void {
        Route::get('/', DashboardController::class)->name('dashboard');
    });
