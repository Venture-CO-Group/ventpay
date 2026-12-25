<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\DocumentPageController;
use App\Modules\Payments\Http\Controllers\CardUpdatePageController;
use App\Modules\Payments\Http\Controllers\HostedOnboardingPageController;
use App\Modules\Payments\Http\Controllers\PaymentLinkPageController;
use App\Modules\Subscriptions\Http\Controllers\CancellationPageController;
use Illuminate\Support\Facades\Route;

// Connect V4c (ADR 0012 7., ADR 0007): the guest's payment-link page. No
// middleware group: no session, no cookie, no CSRF token — the token is the
// whole credential. The return pages carry no token at all, and come first,
// so neither is ever read as one. Throttled per token and per address, both
// keyed by an HMAC — never the raw address (ADR 0007, 12th prohibition).
Route::middleware('throttle:ventpay-pay-link')->group(function (): void {
    Route::get('/m/pay/done', [PaymentLinkPageController::class, 'done'])->name('pay.done');
    Route::get('/m/pay/canceled', [PaymentLinkPageController::class, 'canceled'])->name('pay.canceled');
    Route::get('/m/pay/{token}', [PaymentLinkPageController::class, 'show'])->where('token', '[A-Za-z0-9_-]{43}')->name('pay.link');
    Route::post('/m/pay/{token}', [PaymentLinkPageController::class, 'open'])->where('token', '[A-Za-z0-9_-]{43}')->name('pay.link.open');
    // Connect V6b: pay with one of the guest's own saved cards.
    Route::post('/m/pay/{token}/card', [PaymentLinkPageController::class, 'card'])->where('token', '[A-Za-z0-9_-]{43}')->name('pay.link.card');
});

// Connect V5a (ADR 0012 4., 14. (c)): the hosted onboarding page, the same
// way — no group, no session, no cookie. The refresh comes first, so it is
// never read as a token.
Route::middleware('throttle:ventpay-hosted-onboarding')->group(function (): void {
    Route::post('/m/onboarding/session', [HostedOnboardingPageController::class, 'refresh'])->name('onboarding.session');
    Route::get('/m/onboarding/{token}', [HostedOnboardingPageController::class, 'show'])->where('token', '[A-Za-z0-9_-]{43}')->name('onboarding.landing');
    Route::post('/m/onboarding/{token}', [HostedOnboardingPageController::class, 'start'])->where('token', '[A-Za-z0-9_-]{43}')->name('onboarding.start');
});

// M7.5 (ADR 0009, ADR 0007): the customer's hosted cancellation page, the
// same way — no group, no session, no cookie, no CSRF token; the token is the
// whole credential. Throttled per token and per address, both HMAC-keyed.
Route::middleware('throttle:ventpay-cancel-page')->group(function (): void {
    Route::get('/p/cancel/{token}', [CancellationPageController::class, 'show'])->where('token', '[A-Za-z0-9_-]{43}')->name('cancel.page');
    Route::post('/p/cancel/{token}', [CancellationPageController::class, 'submit'])->where('token', '[A-Za-z0-9_-]{43}')->name('cancel.submit');
});

// M7.6 (ADR 0007): the hosted card update link, the same way — no group, no
// session, no cookie, no CSRF token; the token is the whole credential. The
// return pages carry no token at all and come first, so neither is ever read
// as one. Throttled per token and per address, both HMAC-keyed.
Route::middleware('throttle:ventpay-card-update')->group(function (): void {
    Route::get('/p/card/done', [CardUpdatePageController::class, 'done'])->name('card.done');
    Route::get('/p/card/canceled', [CardUpdatePageController::class, 'canceled'])->name('card.canceled');
    Route::get('/p/card/{token}', [CardUpdatePageController::class, 'show'])->where('token', '[A-Za-z0-9_-]{43}')->name('card.page');
    Route::post('/p/card/{token}', [CardUpdatePageController::class, 'open'])->where('token', '[A-Za-z0-9_-]{43}')->name('card.open');
});

// M7.7 (ADR 0007, D13): the public document page and its PDF, the same way —
// no group, no session, no cookie, no CSRF token; the token is the whole
// credential. Read-only: two GETs. Throttled per token and per address, both
// HMAC-keyed.
Route::middleware('throttle:ventpay-document-page')->group(function (): void {
    Route::get('/p/invoice/{token}', [DocumentPageController::class, 'show'])->where('token', '[A-Za-z0-9_-]{43}')->name('invoice.page');
    Route::get('/p/invoice/{token}/pdf', [DocumentPageController::class, 'pdf'])->where('token', '[A-Za-z0-9_-]{43}')->name('invoice.pdf');
});
