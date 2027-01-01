<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\CancellationController;
use App\Modules\Billing\Http\Controllers\CardUpdateLinkController;
use App\Modules\Billing\Http\Controllers\CheckoutSessionController;
use App\Modules\Billing\Http\Controllers\DocumentLinkController;
use App\Modules\Billing\Http\Controllers\SubscriptionController;
use App\Modules\Billing\Http\Controllers\SubscriptionPreviewController;
use App\Modules\Billing\Http\Controllers\TokenOrderController;
use App\Modules\Catalog\Http\Controllers\CouponController;
use App\Modules\Catalog\Http\Controllers\PlanController;
use App\Modules\Catalog\Http\Controllers\PlanVersionController;
use App\Modules\Catalog\Http\Controllers\PriceController;
use App\Modules\Catalog\Http\Controllers\SellableTokenPackageController;
use App\Modules\Catalog\Http\Controllers\TokenPackageController;
use App\Modules\Entitlements\Http\Controllers\EntitlementController;
use App\Modules\Invoicing\Http\Controllers\InvoiceController;
use App\Modules\Invoicing\Http\Controllers\MerchantBillingDetailsController;
use App\Modules\Invoicing\Http\Controllers\MerchantFiscalDocumentController;
use App\Modules\Invoicing\Http\Controllers\MerchantInvoicerController;
use App\Modules\Metering\Http\Controllers\TokenController;
use App\Modules\Metering\Http\Controllers\UsageController;
use App\Modules\Payments\Http\Controllers\MerchantController;
use App\Modules\Payments\Http\Controllers\MerchantPaymentController;
use App\Modules\Payments\Http\Controllers\MerchantPaymentLinkController;
use App\Modules\Payments\Http\Controllers\MerchantPaymentMethodController;
use App\Modules\Reporting\Http\Controllers\CustomerAccountController;
use App\Modules\Reporting\Http\Controllers\ReportingController;
use App\Modules\Webhooks\Http\Controllers\GatewayWebhookController;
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
    ->middleware(['throttle:ventpay-unauthenticated', 'tenant.scope', 'throttle.tenant:ventpay-api', 'api.log'])
    ->group(function (): void {
        Route::prefix('subscriptions')->group(function (): void {
            // A preview changes nothing, but it is a POST: the question has a
            // body, and a plan version id does not belong in a query string
            // where it ends up in access logs.
            Route::middleware(['scope:subscriptions.read', 'idempotency'])
                ->post('{subscription}/preview', [SubscriptionPreviewController::class, 'preview']);

            Route::middleware(['scope:subscriptions.write', 'idempotency'])
                ->post('{subscription}/change', [SubscriptionPreviewController::class, 'change']);

            // v1.33.0: the seats of a running subscription, the plan unchanged.
            Route::middleware(['scope:subscriptions.write', 'idempotency'])
                ->patch('{subscription}', [SubscriptionPreviewController::class, 'quantity']);

            // Vemoa M3.4 (2026-10-23): read one, end it at the boundary (or
            // now, when asked), and take a boundary cancellation back.
            Route::middleware('scope:subscriptions.read')
                ->get('{subscription}', [SubscriptionController::class, 'show']);

            Route::middleware(['scope:subscriptions.write', 'idempotency'])->group(function (): void {
                Route::post('{subscription}/cancel', [SubscriptionController::class, 'cancel']);
                Route::post('{subscription}/resume', [SubscriptionController::class, 'resume']);
                // M7.5 (ADR 0009): the save offer, taken — at most once.
                Route::post('{subscription}/save-offer/accept', [CancellationController::class, 'accept']);
            });

            // M7.5 (ADR 0009): the one offer a subscription may be shown now.
            Route::middleware('scope:subscriptions.read')
                ->get('{subscription}/save-offer', [CancellationController::class, 'offer']);

            // M7.5 (ADR 0009, ADR 0007): ventPay's hosted cancellation page.
            // `no-store`: the answer carries the token, a bearer address kept
            // nowhere but in the caller's hands; a repeat reaches the handler,
            // which answers the same session without it.
            Route::middleware(['scope:subscriptions.write', 'idempotency:no-store'])
                ->post('{subscription}/cancellation-sessions', [CancellationController::class, 'session']);

            // M7.6 (ADR 0007): ventPay's hosted card update page. `no-store`
            // for the same reason: the answer carries the token, once.
            Route::middleware(['scope:subscriptions.write', 'idempotency:no-store'])
                ->post('{subscription}/card-update-links', [CardUpdateLinkController::class, 'store']);
        });

        // Specifikáció 3.4 point 2, HUMAN-QUEUE #119: send the customer to the
        // provider's hosted page — to save a card and start a subscription,
        // or to replace the card later. Both create something at the
        // provider, so both carry an Idempotency-Key.
        // `no-store`: the answer carries the page's address, a bearer link
        // that is never kept — not in our tables, not in the idempotency
        // store. A repeat reaches the handler, which answers from the
        // checkout it already started.
        Route::middleware(['scope:checkout.write', 'idempotency:no-store'])->group(function (): void {
            Route::post('checkout-sessions', [CheckoutSessionController::class, 'store']);
            Route::post('billing-portal-sessions', [CheckoutSessionController::class, 'portal']);
        });

        // Specifikáció 15.3: what a customer may use. A GET with the
        // reference in the query string, because the consuming app asks this
        // on requests that touch a limit and a cacheable GET is the whole
        // point — a POST would be uncacheable and would not carry an ETag
        // anybody honours.
        Route::middleware('scope:entitlements.read')
            ->get('entitlements', [EntitlementController::class, 'show']);

        // Connect V2a (ADR 0012, owner decisions 2026-12-11): the tenant's
        // merchants — salons taking their guests' money into their own
        // provider account. Prefix-filtered like customers; a foreign id is
        // a 404. The onboarding session hands out a bearer credential for the
        // merchant's account inside `client_bootstrap`: `no-store`, so it is
        // never memoised — a repeat reaches the handler, which answers from
        // its own record without the secret; only a retry after a failure
        // goes to the provider again, with a key derived from this one.
        Route::prefix('merchants')->group(function (): void {
            Route::middleware('scope:merchants.read')->group(function (): void {
                Route::get('/', [MerchantController::class, 'index']);
                Route::get('{merchant}', [MerchantController::class, 'show']);
            });

            Route::middleware(['scope:merchants.write', 'idempotency'])->group(function (): void {
                Route::post('/', [MerchantController::class, 'store']);
                Route::patch('{merchant}', [MerchantController::class, 'update']);
            });

            Route::middleware(['scope:merchants.write', 'idempotency:no-store'])
                ->post('{merchant}/onboarding-sessions', [MerchantController::class, 'onboardingSession']);

            // Connect V7a (ADR 0012 8.): the merchant's own invoicer. The key
            // is write-only, under a scope of its own.
            // The PUT carries the key in its body: the idempotency store keeps a keyed digest of it, not a plain hash
            // (ADR 0014; behaviour unchanged for the caller).
            Route::middleware(['scope:merchants.invoicer.write', 'idempotency:keyed-body'])
                ->put('{merchant}/invoicer', [MerchantInvoicerController::class, 'update']);

            Route::middleware(['scope:merchants.invoicer.write', 'idempotency'])->group(function (): void {
                Route::delete('{merchant}/invoicer', [MerchantInvoicerController::class, 'destroy']);
                Route::post('{merchant}/invoicer/test', [MerchantInvoicerController::class, 'test']);
            });

            // V4b (ADR 0012 12.3): a guest's cards saved at a merchant, and
            // the way to take one back (the mandate is revoked with it).
            // V7b (ADR 0012 8., #152 (e)): the guest's invoice details, from the consumer app.
            Route::middleware(['scope:merchant_payments.write', 'idempotency'])
                ->put('{merchant}/customers/{customer}/billing', [MerchantBillingDetailsController::class, 'update']);
            Route::middleware('scope:merchant_payments.read')
                ->get('{merchant}/customers/{customer}/payment-methods', [MerchantPaymentMethodController::class, 'index']);
            Route::middleware(['scope:merchant_payments.write', 'idempotency'])
                ->delete('{merchant}/customers/{customer}/payment-methods/{payment_method}', [MerchantPaymentMethodController::class, 'destroy']);
        });

        // Connect V4a (ADR 0012 2., 7.): a guest pays a merchant on the
        // provider's hosted page, on the merchant's own account. The answer
        // carries ventPay's own `/r/{token}` link, and only the first answer
        // does: memoised like any create, so a retry with the same key gets
        // the same link and opens no second checkout.
        Route::prefix('merchant-payments')->group(function (): void {
            Route::middleware('scope:merchant_payments.read')->group(function (): void {
                Route::get('/', [MerchantPaymentController::class, 'index']);
                Route::get('{payment}', [MerchantPaymentController::class, 'show']);
                // V4b review S12: a refused refund is visible here.
                Route::get('{payment}/refunds', [MerchantPaymentController::class, 'refunds']);
            });

            Route::middleware(['scope:merchant_payments.write', 'idempotency'])
                ->post('/', [MerchantPaymentController::class, 'store']);

            // V4b (ADR 0012 14. (a)): its own scope. Pending is an answer —
            // memoised, so a retry after a timeout cannot refund twice.
            Route::middleware(['scope:merchant_refunds.write', 'idempotency'])
                ->post('{payment}/refunds', [MerchantPaymentController::class, 'refund']);
        });

        // Connect V7b (ADR 0012 8.): the invoices issued in a merchant's name — read-only.
        Route::middleware('scope:merchant_payments.read')->group(function (): void {
            Route::get('merchant-payments/{payment}/fiscal-documents', [MerchantFiscalDocumentController::class, 'index']);
            Route::get('merchant-fiscal-documents/{document}/pdf', [MerchantFiscalDocumentController::class, 'pdf']);
        });

        // v1.35.0: the final invoice of a booking paid only as a deposit ("after the appointment").
        Route::middleware(['scope:merchant_payments.write', 'idempotency'])
            ->post('merchant-payments/{payment}/final-invoice', [MerchantFiscalDocumentController::class, 'finalInvoice']);

        // Connect V4c (ADR 0012 7.): a payment link — ventPay's own
        // `/m/pay/{token}` page. `no-store`: the answer carries the token, a
        // bearer address kept nowhere but in the caller's hands; a repeat
        // reaches the handler, which answers the same link without it.
        Route::prefix('merchant-payment-links')->group(function (): void {
            Route::middleware(['scope:merchant_payments.write', 'idempotency:no-store'])
                ->post('/', [MerchantPaymentLinkController::class, 'store']);
            Route::middleware(['scope:merchant_payments.write', 'idempotency'])
                ->post('{link}/revoke', [MerchantPaymentLinkController::class, 'revoke']);
        });

        // Vemoa M3.4 (2026-10-23): the customer's issued invoices, and the
        // PDF the invoicer produced for each — read-only, so GET only.
        Route::prefix('invoices')->middleware('scope:invoices.read')->group(function (): void {
            Route::get('/', [InvoiceController::class, 'index']);
            Route::get('{invoice}/pdf', [InvoiceController::class, 'pdf']);
        });

        // M7.7 (ADR 0007): ventPay's public document page for an issued
        // invoice. `invoices.write` (a link hands out the document); `no-store`
        // because the answer carries the token, once.
        Route::prefix('invoices')->middleware(['scope:invoices.write', 'idempotency:no-store'])->group(function (): void {
            Route::post('{invoice}/document-links', [DocumentLinkController::class, 'store']);
        });

        // Specifikáció 16: tokens.
        //
        // Both keys, and they are not the same thing. The Idempotency-Key is
        // the platform's rule for any POST that creates something: a repeated
        // HTTP request gets the first response back, unchanged. The
        // `consumption_key` is the DOMAIN's: ventSign's envelope was signed
        // once, however many different requests report it, from however many
        // retries or workers. A caller that generates a fresh header for every
        // attempt is still charged once, which is the part that matters.
        Route::prefix('tokens')->group(function (): void {
            // `tokens.consume` (M6.15): an app that uses up ONE product's
            // tokens of another app's customers. `token.product` holds it to
            // that product, ahead of the idempotency replay.
            Route::middleware(['scope:tokens.read,tokens.consume', 'token.product'])
                ->get('balance', [TokenController::class, 'balance']);
            Route::middleware(['scope:tokens.write,tokens.consume', 'token.product', 'idempotency'])
                ->post('consume', [TokenController::class, 'consume']);
            Route::middleware(['scope:tokens.write', 'idempotency'])
                ->post('purchase', [TokenController::class, 'purchase']);
        });

        // Read-only by construction: only GET is registered, so a write gets
        // a 405 from the router rather than a 404 that would read as a typo.
        // Specifikáció 3.4: a fogyasztó app négy dolgot lát, és ez az egyik.
        // Két kulcs, két réteg: a platformé (ugyanaz a KÉRÉS ugyanazt a
        // választ kapja) és a jelentőé (ugyanaz a BATCH egyszer kerül pénzbe).
        Route::middleware(['scope:usage.write', 'idempotency'])
            ->post('usage', [UsageController::class, 'record']);

        // ventHub (the customer hub, 2026-12-25): one customer organisation's
        // licences and spend, in forint at MNB rates — ventPay is the only
        // place money is converted. `{customer}` is the caller's OWN reference
        // (a bare ventSSO organisation id gets the caller's prefix); another
        // app's, another tenant's and an unknown one are the same 404.
        // Read-only: only GET is registered.
        Route::prefix('customers/{customer}')
            ->middleware('scope:customers.read')
            ->where(['customer' => '[A-Za-z0-9._:\-]{1,200}'])
            ->group(function (): void {
                Route::get('licences', [CustomerAccountController::class, 'licences']);
                Route::get('spend', [CustomerAccountController::class, 'spend']);
            });

        Route::prefix('reporting')
            ->middleware(['scope:reporting.read', 'throttle.tenant:ventpay-reporting', 'reporting.world'])
            // Reporting reads inside a READ ONLY transaction (a contract test holds it): the
            // developer log's insert would be a write, so these reads are not logged.
            ->withoutMiddleware('api.log')
            ->group(function (): void {
                Route::get('revenue', [ReportingController::class, 'revenue']);
                Route::get('subscriptions', [ReportingController::class, 'subscriptions']);
                Route::get('ledger', [ReportingController::class, 'ledger']);
            });

        // A consumer app sells a package (M6.4b): the order is its billing
        // document, charged off-session.
        Route::prefix('token-orders')->group(function (): void {
            Route::middleware(['scope:tokens.write', 'idempotency'])->post('/', [TokenOrderController::class, 'store']);
            Route::middleware('scope:tokens.read')->get('{order}', [TokenOrderController::class, 'show']);
        });

        // What a consumer app can sell (M6.4b): published, active packages.
        Route::middleware('scope:tokens.read')->get('token-packages', [SellableTokenPackageController::class, 'index']);

        Route::prefix('catalog')->group(function (): void {
            Route::middleware('scope:catalog.read')->group(function (): void {
                Route::get('plans', [PlanController::class, 'index']);
                Route::get('plan-versions/{version}', [PlanVersionController::class, 'show']);
                Route::get('token-packages', [TokenPackageController::class, 'index']);
            });

            Route::middleware(['scope:catalog.write', 'idempotency'])->group(function (): void {
                Route::post('plans', [PlanController::class, 'store']);
                Route::post('plans/{plan}/versions', [PlanVersionController::class, 'store']);
                Route::post('plan-versions/{version}/prices', [PriceController::class, 'store']);
                Route::post('plan-versions/{version}/features', [PlanVersionController::class, 'setFeature']);
                Route::post('plan-versions/{version}/publish', [PlanVersionController::class, 'publish']);
                Route::post('coupons', [CouponController::class, 'store']);
                Route::post('token-packages', [TokenPackageController::class, 'store']);
                Route::post('token-packages/{package}/publish', [TokenPackageController::class, 'publish']);
                Route::post('token-packages/{package}/deactivate', [TokenPackageController::class, 'deactivate']);
                Route::delete('token-packages/{package}', [TokenPackageController::class, 'discard']);
            });
        });
    });

/*
 * Inbound provider webhooks (specifikáció 12.5).
 *
 * Outside /v1 on purpose, and outside every piece of middleware it carries.
 * There is no tenant to scope to — a webhook arrives unauthenticated and names
 * an opaque reference — and no `Idempotency-Key`, because the caller is a
 * payment provider and providers do not send one. The event id is the key, and
 * the unique index on it is where a repeat delivery stops.
 *
 * It is unversioned for the same reason: it is not part of the /v1 contract
 * that consumer apps read. Its shape is the provider's, and it changes when
 * the provider's does.
 *
 * The provider is a path segment against a closed list, so the URL a provider
 * is given is its own — and a second gateway is one more entry here, not a
 * second controller.
 */
Route::prefix('webhooks')
    // A public endpoint with no ceiling is a way to fill a disk with signed
    // rubbish — or unsigned, which costs an HMAC each. Generous, because a
    // 429 means a retry and eventually a disabled endpoint, and losing the
    // channel is worse than absorbing a burst.
    ->middleware('throttle:ventpay-webhook')
    ->group(function (): void {
        // Connect (ADR 0012 11.): the connected accounts' endpoint, its own
        // signing secret. Only a provider with Connect is on the list.
        Route::post('{provider}-connect', [GatewayWebhookController::class, 'connect'])
            ->whereIn('provider', ['stripe']);

        Route::post('{provider}', GatewayWebhookController::class)
            // The closed list, and the second name on it. Not `[a-z]+`: the
            // segment is what a caller CLAIMS to be, and an open pattern turns
            // every unknown name into an adapter lookup that raises from
            // inside the controller instead of a 404 at the edge.
            ->whereIn('provider', ['stripe', 'simplepay', 'elavon']);
    });
