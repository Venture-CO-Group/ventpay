<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\SubscriptionPreviewController;
use App\Modules\Catalog\Http\Controllers\CouponController;
use App\Modules\Catalog\Http\Controllers\PlanController;
use App\Modules\Catalog\Http\Controllers\PlanVersionController;
use App\Modules\Catalog\Http\Controllers\PriceController;
use Illuminate\Support\Facades\Route;

/*
 * The /v1 contract. Adding is allowed, changing is not: a field that a
 * consumer app reads cannot be renamed or removed without breaking it.
 *
 * Every route is tenant-scoped, and every state-changing one needs an
 * Idempotency-Key — a retried POST must not create a second plan any more than
 * it may take a second payment.
 */
Route::prefix('v1')
    // Per tenant and per client, because an admin API with no ceiling is a
    // denial of service waiting for a broken retry loop (spec 18.2).
    // The unauthenticated ceiling comes first: ScopeTenant aborts with 401
    // before anything after it runs, so a limiter behind it never sees a
    // request with a bad token.
    ->middleware(['throttle:ventpay-unauthenticated', 'tenant.scope', 'throttle.tenant:ventpay-api'])
    ->group(function (): void {
        Route::prefix('subscriptions')->group(function (): void {
            // A preview changes nothing, but it is a POST: the question has a
            // body, and a plan version id does not belong in a query string
            // where it ends up in access logs.
            Route::middleware(['scope:subscriptions.read', 'idempotency'])
                ->post('{subscription}/preview', [SubscriptionPreviewController::class, 'preview']);

            Route::middleware(['scope:subscriptions.write', 'idempotency'])
                ->post('{subscription}/change', [SubscriptionPreviewController::class, 'change']);
        });

        Route::prefix('catalog')->group(function (): void {
            Route::middleware('scope:catalog.read')->group(function (): void {
                Route::get('plans', [PlanController::class, 'index']);
                Route::get('plan-versions/{version}', [PlanVersionController::class, 'show']);
            });

            Route::middleware(['scope:catalog.write', 'idempotency'])->group(function (): void {
                Route::post('plans', [PlanController::class, 'store']);
                Route::post('plans/{plan}/versions', [PlanVersionController::class, 'store']);
                Route::post('plan-versions/{version}/prices', [PriceController::class, 'store']);
                Route::post('plan-versions/{version}/features', [PlanVersionController::class, 'setFeature']);
                Route::post('plan-versions/{version}/publish', [PlanVersionController::class, 'publish']);
                Route::post('coupons', [CouponController::class, 'store']);
            });
        });
    });
