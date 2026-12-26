<?php

declare(strict_types=1);

use App\Modules\Admin\Domain\ListKind;
use App\Modules\Admin\Http\Controllers\AdminCreditController;
use App\Modules\Admin\Http\Controllers\AdminMerchantRefundController;
use App\Modules\Admin\Http\Controllers\AdminRefundController;
use App\Modules\Admin\Http\Controllers\AuditController;
use App\Modules\Admin\Http\Controllers\BroadcastingAuthController;
use App\Modules\Admin\Http\Controllers\CatalogueController;
use App\Modules\Admin\Http\Controllers\CataloguePlanController;
use App\Modules\Admin\Http\Controllers\CataloguePlanWizardController;
use App\Modules\Admin\Http\Controllers\CatalogueTokenPackagesController;
use App\Modules\Admin\Http\Controllers\ConnectorsController;
use App\Modules\Admin\Http\Controllers\ConnectorSecretsController;
use App\Modules\Admin\Http\Controllers\ConnectorTestController;
use App\Modules\Admin\Http\Controllers\ConnectorWritesController;
use App\Modules\Admin\Http\Controllers\CouponsController;
use App\Modules\Admin\Http\Controllers\CouponWizardController;
use App\Modules\Admin\Http\Controllers\CurrencyStatementController;
use App\Modules\Admin\Http\Controllers\CustomerController;
use App\Modules\Admin\Http\Controllers\CustomerNotificationsController;
use App\Modules\Admin\Http\Controllers\CustomerNotificationWritesController;
use App\Modules\Admin\Http\Controllers\CustomersController;
use App\Modules\Admin\Http\Controllers\DashboardController;
use App\Modules\Admin\Http\Controllers\DeveloperLogController;
use App\Modules\Admin\Http\Controllers\DocumentController;
use App\Modules\Admin\Http\Controllers\DocumentLinkController;
use App\Modules\Admin\Http\Controllers\DocumentsController;
use App\Modules\Admin\Http\Controllers\DunningController;
use App\Modules\Admin\Http\Controllers\DunningOverrideController;
use App\Modules\Admin\Http\Controllers\DunningProcessController;
use App\Modules\Admin\Http\Controllers\IntegrationSetupController;
use App\Modules\Admin\Http\Controllers\IntegrationSetupsController;
use App\Modules\Admin\Http\Controllers\IntegrationSetupStepsController;
use App\Modules\Admin\Http\Controllers\LedgerController;
use App\Modules\Admin\Http\Controllers\LedgerJournalController;
use App\Modules\Admin\Http\Controllers\ListExportController;
use App\Modules\Admin\Http\Controllers\MembersController;
use App\Modules\Admin\Http\Controllers\MerchantController;
use App\Modules\Admin\Http\Controllers\MerchantPaymentController;
use App\Modules\Admin\Http\Controllers\MerchantPaymentsController;
use App\Modules\Admin\Http\Controllers\MerchantsController;
use App\Modules\Admin\Http\Controllers\NotificationsController;
use App\Modules\Admin\Http\Controllers\PaymentController;
use App\Modules\Admin\Http\Controllers\PaymentsController;
use App\Modules\Admin\Http\Controllers\PlatformDashboardController;
use App\Modules\Admin\Http\Controllers\ReportExportController;
use App\Modules\Admin\Http\Controllers\ReportPeriodCloseController;
use App\Modules\Admin\Http\Controllers\ReportsController;
use App\Modules\Admin\Http\Controllers\RestoreAfterLostDisputeController;
use App\Modules\Admin\Http\Controllers\RetentionController;
use App\Modules\Admin\Http\Controllers\RevealSigningKeyController;
use App\Modules\Admin\Http\Controllers\RoleLimitsController;
use App\Modules\Admin\Http\Controllers\SavedViewsController;
use App\Modules\Admin\Http\Controllers\SearchController;
use App\Modules\Admin\Http\Controllers\SelectModeController;
use App\Modules\Admin\Http\Controllers\SelectTenantController;
use App\Modules\Admin\Http\Controllers\SignInController;
use App\Modules\Admin\Http\Controllers\StepUpController;
use App\Modules\Admin\Http\Controllers\SubscriptionsController;
use App\Modules\Admin\Http\Controllers\TeamController;
use App\Modules\Admin\Http\Controllers\TeamWritesController;
use App\Modules\Admin\Http\Controllers\TokenPackageWizardController;
use App\Modules\Admin\Http\Controllers\TokensController;
use App\Modules\Admin\Http\Controllers\TokenWalletController;
use App\Modules\Admin\Http\Controllers\WebhookReplayController;
use App\Modules\Admin\Http\Middleware\ShareAdminContext;
use Illuminate\Support\Facades\Route;

/*
 * The admin interface (specifikáció 20).
 *
 * SEPARATE FROM `api.php` AND FROM `web.php`, because it is a different
 * contract with different rules. `/v1` is a versioned API that consuming apps
 * depend on and that cannot break; this is a browser surface that changes
 * shape whenever the screens do. Mixing them would make an admin table's
 * column a breaking change for ventStudio.
 *
 * THE ROLE IS PART OF THE ROUTE, by the owner's decision of 2026-09-21: per
 * screen, not one check at the door. A screen that inherits its permission
 * from the front door inherits the loosest one anybody ever needed — and the
 * connectors screen shows the live switches that decide whether real money
 * moves (and will exchange secrets once HUMAN-QUEUE #22 / #71 allow it).
 *
 * `ShareAdminContext` IS HERE AND NOT ON THE GLOBAL `web` STACK. It shares the
 * signed-in identity into Inertia's props, and on the global stack it would
 * do that for any page anybody ever renders with Inertia — including one
 * added to `web.php` with no admin guard at all. The second reviewer showed
 * the one line that would have leaked it.
 *
 * AND THROTTLED. These screens run the same whole-table reporting reads the
 * API rate-limits for exactly this reason (config: "Reporting reads whole
 * tables to answer one question, and it shares a database with the payment
 * path"). An unthrottled admin page is the same query with the limiter taken
 * off.
 */
/*
 * THE SIGN-IN, through ventSSO (Authorization Code + PKCE). The only routes
 * that write an admin identity into the session, and only from tokens that
 * passed every check (`VentSsoOidc`). Throttled like the screens: the
 * callback costs a token exchange and a JWKS lookup.
 */
Route::middleware(['web', ShareAdminContext::class, 'throttle:ventpay-admin'])
    ->prefix('auth')
    ->name('auth.')
    ->group(function (): void {
        Route::get('/login', [SignInController::class, 'login'])->name('login');
        Route::get('/callback', [SignInController::class, 'callback'])->name('callback');
        Route::post('/logout', [SignInController::class, 'logout'])->name('logout');
        Route::get('/signed-out', [SignInController::class, 'signedOut'])->name('signed-out');
    });

Route::middleware(['web', ShareAdminContext::class, 'throttle:ventpay-admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function (): void {
        // Looking at one tenant's figures: the mildest role there is.
        Route::middleware('admin.session:readonly')->group(function (): void {
            Route::get('/', DashboardController::class)->name('dashboard');
            Route::get('/subscriptions', SubscriptionsController::class)->defaults('list', 'subscriptions')->name('subscriptions');
            Route::post('/tenant', SelectTenantController::class)->name('tenant.select');
            // The world in view (ADR 0004 §7): the session's, test or live.
            Route::post('/mode', SelectModeController::class)->name('mode.select');

            // The command palette (ADR 0010). A POST so a name or an e-mail
            // never reaches a URL; a read, so no Idempotency-Key. What it
            // returns is narrowed by role inside, to what the lists show.
            Route::post('/search', SearchController::class)
                ->middleware('throttle:ventpay-admin-search')
                ->name('search');

            // The bell (U3). Any admin role: an alarm is a question for
            // whoever is looking. The two writes are bound to the session's
            // tenant and world and carry an Idempotency-Key.
            Route::get('/notifications', [NotificationsController::class, 'index'])->name('notifications');
            // M7.2: signs the shell socket's subscription to ITS channel (this
            // session's tenant and world). A read of the session, no write: no
            // key. 404 while Reverb is off; the bell polls either way.
            Route::post('/broadcasting/auth', BroadcastingAuthController::class)->name('broadcasting.auth');
            // Saved views and exports of the lists (U5). A view is the signed-in
            // administrator's own; the role of the list is checked inside, per list.
            Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                Route::post('/views', [SavedViewsController::class, 'store'])->name('views.store');
                Route::patch('/views/{view}', [SavedViewsController::class, 'rename'])->whereUuid('view')->name('views.rename');
                Route::delete('/views/{view}', [SavedViewsController::class, 'destroy'])->whereUuid('view')->name('views.destroy');
                Route::post('/subscriptions/export', [ListExportController::class, 'store'])->defaults('list', 'subscriptions')->name('subscriptions.export');
            });
            // Fetching an export. The links are signed, short-lived and for the
            // administrator who asked (checked inside, against the session).
            Route::middleware(['admin.tenant'])->group(function (): void {
                Route::get('/exports/stream/{list}', [ListExportController::class, 'stream'])
                    ->whereIn('list', array_map(fn (ListKind $k): string => $k->value, ListKind::cases()))
                    ->middleware('signed:relative')->name('exports.stream');
                Route::get('/exports/{export}', [ListExportController::class, 'show'])->whereUuid('export')->name('exports.show');
                Route::get('/exports/{export}/download', [ListExportController::class, 'download'])->whereUuid('export')
                    ->middleware('signed:relative')->name('exports.download');
            });
            Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                Route::post('/notifications/read-all', [NotificationsController::class, 'readAll'])->name('notifications.read-all');
                Route::post('/notifications/{notification}/read', [NotificationsController::class, 'read'])->whereUuid('notification')->name('notifications.read');
            });
        });

        // Who the customers ARE: names, e-mail addresses, tax identities.
        // Personal data, so `support` and above — `readonly` reads revenue
        // figures and has no need to know whose they are.
        Route::middleware('admin.session:support')->group(function (): void {
            Route::get('/customers', CustomersController::class)->defaults('list', 'customers')->name('customers');
            Route::get('/customers/{customer}', CustomerController::class)->name('customer');
            Route::post('/customers/export', [ListExportController::class, 'store'])
                ->middleware(['admin.tenant', 'idempotency'])->defaults('list', 'customers')->name('customers.export');
        });

        // Money: amounts, tax, fiscal serial numbers. `finance` and above.
        Route::middleware('admin.session:finance')->group(function (): void {
            Route::get('/documents', DocumentsController::class)->defaults('list', 'documents')->name('documents');
            Route::get('/documents/{document}', DocumentController::class)->name('document');
            Route::get('/payments', PaymentsController::class)->defaults('list', 'payments')->name('payments');
            Route::get('/payments/{payment}', PaymentController::class)->name('payment');
            Route::get('/dunning', DunningController::class)->defaults('list', 'dunning')->name('dunning');
            Route::get('/dunning/{process}', DunningProcessController::class)->name('dunning.process');
            // THE OVERRIDE — the admin's first write with money behind it.
            // The session's tenant is bound first, because the idempotency
            // record is per tenant; then `admin.tenant.active` refuses a
            // kivezetett (offboarded) tenant's write before the key is even
            // asked for (HUMAN-QUEUE #80 a). A reason is required by the
            // form request. Neither action charges.
            //
            // RESCHEDULE and STOP split, deliberately (HUMAN-QUEUE #80
            // review, PR #100): a reschedule asks the card again on a new
            // schedule — money-moving, guarded. A stop only ever ends the
            // chase; it is the same kill switch a gateway's own `stop`
            // below is, and stays reachable on an offboarded tenant.
            Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency'])->group(function (): void {
                Route::post('/dunning/{process}/reschedule', [DunningOverrideController::class, 'reschedule'])->name('dunning.reschedule');
            });
            Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                Route::post('/dunning/{process}/stop', [DunningOverrideController::class, 'stop'])->name('dunning.stop');
                // M7.7 (ADR 0007): withdraws a document's public link. Like a
                // stop, it only ever ends something.
                Route::post('/documents/{document}/public-link/revoke', [DocumentLinkController::class, 'revoke'])->whereUuid('document')->name('documents.public-link.revoke');
            });
            // The export of each list (U5): a POST with an Idempotency-Key — it
            // may queue a job and it audits who asked for what.
            Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                foreach (['documents', 'payments', 'dunning', 'tokens'] as $list) {
                    Route::post("/{$list}/export", [ListExportController::class, 'store'])->defaults('list', $list)->name("{$list}.export");
                }
                Route::post('/merchants/export', [ListExportController::class, 'store'])->defaults('list', 'merchants')->name('merchants.export');
                Route::post('/merchant-payments/export', [ListExportController::class, 'store'])->defaults('list', 'merchant_payments')->name('merchant-payments.export');
            });
            // THE HUMAN MONEY ACTIONS (UI v2 U9, ADR 0005): a refund and a
            // credit note, from the admin. `finance` is the floor; the person's
            // role limit and the step-up are asked INSIDE
            // (`AuthorizeSensitiveOperation`), because they depend on the
            // amount. Never `/v1` (D14). Money moves, so `admin.tenant.active`:
            // an offboarded tenant takes no refund.
            Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency'])->group(function (): void {
                Route::post('/payments/{payment}/refund', AdminRefundController::class)->whereUuid('payment')->name('payments.refund');
                Route::post('/documents/{document}/credit', AdminCreditController::class)->whereUuid('document')->name('documents.credit');
                // Connect V6a: a merchant payment's refund, on the merchant's
                // account — the same door, the V4b Domain call behind it.
                Route::post('/merchant-payments/{payment}/refund', AdminMerchantRefundController::class)->whereUuid('payment')->name('merchant-payments.refund');
            });
            // THE STEP-UP (ADR 0005, HUMAN-QUEUE #125): to ventSSO for a fresh
            // second factor, and back. Reads the session's tenant and world;
            // a GET, as an OIDC round trip is.
            Route::middleware(['admin.tenant'])->group(function (): void {
                Route::get('/step-up/complete', [StepUpController::class, 'complete'])->name('step-up.complete');
                Route::get('/step-up/{challenge}', [StepUpController::class, 'start'])->whereUuid('challenge')->name('step-up.start');
            });
            Route::get('/ledger', LedgerController::class)->name('ledger');
            // M7.10: the accounting report ("Riportok"). Money, tax and fiscal
            // serial numbers, so `finance` and above — the close and the file
            // requests included. Reads of the report and of a file are GETs; the
            // two writes carry an Idempotency-Key.
            Route::middleware('admin.session:finance')->group(function (): void {
                Route::get('/reports', ReportsController::class)->name('reports');
                Route::middleware(['admin.tenant'])->group(function (): void {
                    Route::get('/reports/exports/{export}', [ReportExportController::class, 'show'])->whereUuid('export')->name('reports.exports.show');
                    Route::get('/reports/exports/{export}/download', [ReportExportController::class, 'download'])->whereUuid('export')
                        ->middleware('signed:relative')->name('reports.exports.download');
                });
                Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                    Route::post('/reports/exports', [ReportExportController::class, 'store'])->name('reports.exports.store');
                    // M7.11: a per-currency statement file; polled and fetched on the export routes above.
                    Route::post('/reports/statements', [CurrencyStatementController::class, 'store'])->name('reports.statements.store');
                });
                Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency'])->group(function (): void {
                    Route::post('/reports/periods/{period}/close', ReportPeriodCloseController::class)->name('reports.periods.close');
                });
            });
            Route::get('/ledger/journal', LedgerJournalController::class)->name('ledger.journal');
            Route::get('/tokens', TokensController::class)->defaults('list', 'tokens')->name('tokens');
            Route::get('/tokens/{wallet}', TokenWalletController::class)->name('tokens.wallet');
            // Connect V6a: the merchants and their payments, read-only. The
            // world switch is the livemode filter (RLS); no provider field.
            Route::get('/merchants', MerchantsController::class)->defaults('list', 'merchants')->name('merchants');
            Route::get('/merchants/{merchant}', MerchantController::class)->whereUuid('merchant')->name('merchant');
            Route::get('/merchant-payments', MerchantPaymentsController::class)->defaults('list', 'merchant_payments')->name('merchant-payments');
            Route::get('/merchant-payments/{payment}', MerchantPaymentController::class)->whereUuid('payment')->name('merchant-payment');
            // Prices, and coupon codes — a live code is a redeemable discount.
            Route::get('/catalog', CatalogueController::class)->name('catalog');
            // The wizards (UI v2, U7). The `new` pages come BEFORE the
            // `{plan}` wildcard, which would otherwise read "new" as an id.
            Route::get('/catalog/plans/new', [CataloguePlanWizardController::class, 'create'])->name('catalog.plan.new');
            Route::get('/catalog/plans/{plan}', CataloguePlanController::class)->name('catalog.plan');
            Route::get('/catalog/plans/{plan}/versions/{version}/setup', [CataloguePlanWizardController::class, 'setup'])->whereUuid(['plan', 'version'])->name('catalog.plan.setup');
            Route::get('/catalog/coupons', CouponsController::class)->name('catalog.coupons');
            Route::get('/catalog/coupons/new', [CouponWizardController::class, 'create'])->name('catalog.coupon.new');
            Route::get('/catalog/token-packages', CatalogueTokenPackagesController::class)->name('catalog.token-packages');
            Route::get('/catalog/token-packages/new', [TokenPackageWizardController::class, 'create'])->name('catalog.token-package.new');
            // M7.5 (ADR 0009): save offers (a coupon is a redeemable discount,
            // so the coupons' threshold) and the cancellation statistics.
            Route::get('/retention', [RetentionController::class, 'show'])->name('retention');

            // The wizards' steps that only CHECK a step (nothing written, so
            // no key) — the same rules the write uses, run on the server.
            Route::middleware('admin.tenant')->group(function (): void {
                Route::post('/catalog/coupons/validate', [CouponWizardController::class, 'validateStep'])->name('catalog.coupon.validate');
                Route::post('/catalog/token-packages/validate', [TokenPackageWizardController::class, 'validateStep'])->name('catalog.token-package.validate');
            });

            // The wizards' WRITES: the catalogue contracts' own calls — each
            // audited by the Catalog module — behind an Idempotency-Key, and
            // refused on a kivezetett (offboarded) tenant like every other
            // admin write with money behind it (prices are).
            Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency'])->group(function (): void {
                Route::post('/catalog/plans', [CataloguePlanWizardController::class, 'store'])->name('catalog.plan.store');
                Route::post('/catalog/plans/{plan}/versions', [CataloguePlanWizardController::class, 'draft'])->whereUuid('plan')->name('catalog.plan.draft');
                Route::post('/catalog/plans/{plan}/versions/{version}/prices', [CataloguePlanWizardController::class, 'addPrice'])->whereUuid(['plan', 'version'])->name('catalog.plan.price');
                Route::post('/catalog/plans/{plan}/versions/{version}/overrides', [CataloguePlanWizardController::class, 'setOverride'])->whereUuid(['plan', 'version'])->name('catalog.plan.override');
                Route::post('/catalog/plans/{plan}/versions/{version}/overrides/remove', [CataloguePlanWizardController::class, 'removeOverride'])->whereUuid(['plan', 'version'])->name('catalog.plan.override.remove');
                Route::post('/catalog/plans/{plan}/versions/{version}/publish', [CataloguePlanWizardController::class, 'publish'])->whereUuid(['plan', 'version'])->name('catalog.plan.publish');
                Route::post('/catalog/coupons', [CouponWizardController::class, 'store'])->name('catalog.coupon.store');
                Route::post('/catalog/token-packages', [TokenPackageWizardController::class, 'store'])->name('catalog.token-package.store');
                Route::post('/catalog/token-packages/{package}/publish', [TokenPackageWizardController::class, 'publish'])->whereUuid('package')->name('catalog.token-package.publish');
                Route::post('/retention/offers', [RetentionController::class, 'store'])->name('retention.offer.store');
                Route::post('/retention/offers/{offer}/deactivate', [RetentionController::class, 'deactivate'])->whereUuid('offer')->name('retention.offer.deactivate');
            });
        });

        // Every write, who and what changed: the widest view there is, so
        // `admin` — customer data changes and connector changes are in it.
        Route::middleware('admin.session:admin')->group(function (): void {
            Route::get('/audit', AuditController::class)->name('audit');
            // Which notifications reach a customer, and the variables ventPay
            // sends ventMail for each. Read-only here; the switch is the owner's.
            Route::get('/customer-notifications', CustomerNotificationsController::class)->name('customer-notifications');
            // U12: the redacted developer log. Reading is `admin`; the replay below is owner only.
            Route::get('/developer', DeveloperLogController::class)->name('developer');
            // The membership mirror, read-only (ADR 0006): names and e-mail
            // addresses of colleagues, so `admin` — stricter than `support`,
            // which may read customers. No write route exists (HUMAN-QUEUE #126).
            Route::get('/members', MembersController::class)->name('members');
            // The ventPay operator team, read from ventSSO (service member API,
            // HUMAN-QUEUE #126): the people who run ventPay, not a tenant's.
            Route::get('/team', TeamController::class)->name('team');
        });

        // The operator team's writes go to ventSSO — never to a local table —
        // as `admin` or `owner`, each with an Idempotency-Key and a closed
        // reason code. `admin.tenant` is here for the key store and the audit
        // trail, both of which are per tenant: the line lands in the selected
        // tenant's trail. `{user}` is ventSSO's numeric user id, or no route.
        Route::middleware(['admin.session:admin', 'admin.tenant', 'idempotency'])->prefix('/team')->group(function (): void {
            Route::post('/invitations', [TeamWritesController::class, 'invite'])->name('team.invite');
            Route::post('/members/{user}/role', [TeamWritesController::class, 'changeRole'])->where('user', '[1-9][0-9]{0,17}')->name('team.role');
            Route::post('/members/{user}/deactivate', [TeamWritesController::class, 'deactivate'])->where('user', '[1-9][0-9]{0,17}')->name('team.deactivate');
            Route::post('/members/{user}/reactivate', [TeamWritesController::class, 'reactivate'])->where('user', '[1-9][0-9]{0,17}')->name('team.reactivate');
        });

        // The connectors' "connection test" (UI v2 U8): a harmless authenticated
        // read per connector. `finance` and up — the Domain services ask for
        // the same role again — with an Idempotency-Key, and a tight rate
        // limit because every call leaves the building.
        // The screen itself is `finance` too (owner decision, UI v2 U8): the
        // writes on it stay `owner`, and the page says so via `canManage`.
        Route::middleware('admin.session:finance')->group(function (): void {
            Route::get('/connectors', ConnectorsController::class)->name('connectors');
        });

        Route::middleware(['admin.session:finance', 'admin.tenant', 'idempotency', 'throttle:ventpay-admin-connection-test'])->group(function (): void {
            Route::post('/connectors/gateways/{account}/test', [ConnectorTestController::class, 'gateway'])->whereUuid('account')->name('connectors.gateway.test');
            Route::post('/connectors/invoicers/{account}/test', [ConnectorTestController::class, 'invoicer'])->whereUuid('account')->name('connectors.invoicer.test');
            Route::post('/connectors/fx/test', [ConnectorTestController::class, 'fx'])->name('connectors.fx.test');
        });

        // EVERY tenant at once, AGGREGATED. `owner`, and nothing less.
        //
        // AND THIS GUARDS THE AGGREGATE, NOT THE DATA — said plainly because
        // the role hierarchy above makes it look like a boundary and it is
        // not. A `readonly` administrator receives the whole tenant list, may
        // select any of them, and can read the same figures one tenant at a
        // time with N requests. Owner decision, 2026-09-22: this is an
        // internal back-office, and anybody who gets through the door sees
        // every tenant; only the combined view needs `owner`.
        //
        // If that ever changes, the material exists: `workspace_members` is
        // already a tenant-scoped table, and the narrowing belongs in
        // `AdminScope::selectableTenants()` where every screen would inherit
        // it at once.
        Route::middleware('admin.session:owner')->group(function (): void {
            Route::get('/platform', PlatformDashboardController::class)
                ->middleware('throttle:ventpay-admin-platform')
                ->name('platform');
            // Provider accounts and the live switches — the spec's super_admin.
            // No secret is stored to show (HUMAN-QUEUE #22) and a LIVE switch
            // is never flipped from here or from code.

            // HUMAN-QUEUE #71 (b), (c): the owner's writes on the accounts —
            // a gateway's switch for new charges, and which invoicer account
            // new documents start on. Reason, audit, Idempotency-Key.
            // `admin.tenant.active`: HUMAN-QUEUE #80 (a) — refused on a
            // kivezetett (offboarded) tenant, same as the dunning override.
            //
            // STOP IS THE EXCEPTION (HUMAN-QUEUE #80 review, PR #100): it
            // only ever stops new charges — a kill switch, never a new
            // charge or a new fiscal number range — and stays reachable on
            // an offboarded tenant, the same way the dunning stop does.
            Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency'])->group(function (): void {
                // A uuid, or no route: anything else reached Postgres as an
                // invalid uuid and came back a 500.
                Route::post('/connectors/gateways/{account}/resume', [ConnectorWritesController::class, 'resumeGateway'])->whereUuid('account')->name('connectors.gateway.resume');
                // The tenant's gateway for the bound world (owner decision,
                // 2026-11-01): new charges and new cards go through it.
                Route::post('/connectors/gateways/{account}/activate', [ConnectorWritesController::class, 'activateGateway'])->whereUuid('account')->name('connectors.gateway.activate');
                Route::post('/connectors/invoicers/{account}/activate', [ConnectorWritesController::class, 'activateInvoicer'])->whereUuid('account')->name('connectors.invoicer.activate');
            });
            // The per-role money limits (UI v2 U9, ADR 0005): owner only,
            // audited, Idempotency-Key. `owner` is no row in the table, and
            // the route refuses it and any unknown role (404).
            Route::get('/settings/role-limits', [RoleLimitsController::class, 'show'])->name('settings.role-limits');
            Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                Route::post('/settings/role-limits/{role}', [RoleLimitsController::class, 'update'])->whereIn('role', ['admin', 'finance', 'support', 'readonly'])->name('settings.role-limits.update');
            });
            // The restore after a lost dispute (HUMAN-QUEUE #105 b): the same
            // Domain act as the console command, for the owner, with a reason.
            // It puts a subscription back into service: `admin.tenant.active`.
            Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency'])->group(function (): void {
                Route::post('/subscriptions/{subscription}/restore-after-dispute', RestoreAfterLostDisputeController::class)->whereUuid('subscription')->name('subscriptions.restore-after-dispute');
            });
            // The owner's switch for one customer notification (U10): audited,
            // Idempotency-Key. Not `admin.tenant.active` — it moves no money
            // and switching a notice OFF must stay reachable.
            Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                Route::post('/customer-notifications/{event}', CustomerNotificationWritesController::class)->where('event', '[a-z0-9_.]+')->name('customer-notifications.update');
            });
            Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency'])->group(function (): void {
                Route::post('/developer/deliveries/{delivery}/replay', WebhookReplayController::class)->whereUuid('delivery')->name('developer.replay');
            });
            // M7.8b (ADR 0014): the owner enters a connector key — write-only, never shown again. `keyed-body`:
            // the idempotency store keeps a keyed digest of the request, not a plain hash of a secret. Replacing a
            // key puts an account back into service, so an offboarded tenant is refused; removing one is not guarded.
            Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency:keyed-body', 'throttle:ventpay-admin-connection-test'])->group(function (): void {
                Route::post('/connectors/gateways/{account}/secret', [ConnectorSecretsController::class, 'replaceGateway'])->whereUuid('account')->name('connectors.gateway.secret');
                Route::post('/connectors/invoicers/{account}/secret', [ConnectorSecretsController::class, 'replaceInvoicer'])->whereUuid('account')->name('connectors.invoicer.secret');
            });
            Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                Route::post('/connectors/gateways/{account}/secret/remove', [ConnectorSecretsController::class, 'removeGateway'])->whereUuid('account')->name('connectors.gateway.secret.remove');
                Route::post('/connectors/invoicers/{account}/secret/remove', [ConnectorSecretsController::class, 'removeInvoicer'])->whereUuid('account')->name('connectors.invoicer.secret.remove');
            });
            Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                Route::post('/connectors/gateways/{account}/stop', [ConnectorWritesController::class, 'stopGateway'])->whereUuid('account')->name('connectors.gateway.stop');
            });
        });

        // The self-service integration wizard (ADR 0003, owner decision
        // 2026-10-01). `wizard.enabled` is OUTERMOST: off, every route here
        // is a 404 before `admin.session` is even asked, the same 404 an
        // administrator with no role at all would get on a live
        // deployment — the switch being off is the ordinary state, not a
        // refusal worth a sentence.
        //
        // `admin.session:admin` for the whole group: owner AND admin may
        // run the wizard (the role hierarchy satisfies `admin` for an
        // owner too). `complete` narrows further, but through the DOMAIN
        // (`ServiceClients::attestCredential()` itself requires `owner`) —
        // not a second route-level role, so this table stays one row.
        Route::middleware('wizard.enabled')->group(function (): void {
            Route::middleware('admin.session:admin')->group(function (): void {
                Route::get('/integrations', [IntegrationSetupsController::class, 'index'])->name('integrations');
                Route::get('/integrations/{setup}', IntegrationSetupController::class)->whereUuid('setup')->name('integrations.show');

                // `admin.tenant.active` (HUMAN-QUEUE #80 review, PR #100):
                // every one of these either creates or activates something
                // — a setup, a service client, a webhook endpoint, a signing
                // key — on a tenant the owner decided has left.
                Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency'])->group(function (): void {
                    Route::post('/integrations', [IntegrationSetupsController::class, 'store'])->name('integrations.store');
                    Route::post('/integrations/{setup}/scopes', [IntegrationSetupStepsController::class, 'scopes'])->whereUuid('setup')->name('integrations.scopes');
                    Route::post('/integrations/{setup}/client', [IntegrationSetupStepsController::class, 'client'])->whereUuid('setup')->name('integrations.client');
                    Route::post('/integrations/{setup}/endpoint', [IntegrationSetupStepsController::class, 'endpoint'])->whereUuid('setup')->name('integrations.endpoint');
                    Route::post('/integrations/{setup}/probe', [IntegrationSetupStepsController::class, 'probe'])->whereUuid('setup')->name('integrations.probe');
                    Route::post('/integrations/{setup}/awaiting', [IntegrationSetupStepsController::class, 'awaiting'])->whereUuid('setup')->name('integrations.awaiting');
                    Route::post('/integrations/{setup}/complete', [IntegrationSetupStepsController::class, 'complete'])->whereUuid('setup')->name('integrations.complete');
                });

                // `abandon` IS THE EXCEPTION (HUMAN-QUEUE #80 review, PR
                // #100): it only ever revokes — deactivates the endpoint,
                // revokes the service client — and never creates or
                // activates anything, the same shape as the two `stop`s
                // above.
                Route::middleware(['admin.tenant', 'idempotency'])->group(function (): void {
                    Route::post('/integrations/{setup}/abandon', [IntegrationSetupStepsController::class, 'abandon'])->whereUuid('setup')->name('integrations.abandon');
                });

                // The signing key, once (ADR 0003 "Titkok"): its own
                // idempotency mode — `no-store` — so the response carrying
                // the secret is never written to the idempotency store.
                Route::middleware(['admin.tenant', 'admin.tenant.active', 'idempotency:no-store'])->group(function (): void {
                    Route::post('/integrations/{setup}/signing-key', RevealSigningKeyController::class)->whereUuid('setup')->name('integrations.signing-key');
                });
            });
        });
    });
