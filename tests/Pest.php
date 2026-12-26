<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Doubles\InMemorySecretSealer;
use Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Contract', 'Golden', 'Unit');

/**
 * The eighteen ventPay modules. The eighteenth, Integrations, is ADR 0003's
 * self-service wizard (owner decision, 2026-10-01) — see
 * docs/adr/0003-integration-wizard.md and
 * docs/ventpay-specifikacio.md chapter 5.
 *
 * @return list<string>
 */
function ventpay_modules(): array
{
    return [
        'Platform', 'Identity', 'Customers', 'Catalog', 'Subscriptions', 'Metering',
        'Billing', 'Tax', 'Payments', 'Invoicing', 'Ledger', 'Dunning', 'Fx',
        'Entitlements', 'Webhooks', 'Reporting', 'Admin', 'Integrations',
    ];
}

/**
 * A customer the tax does not concern: a billing address outside the Union,
 * so the tax engine decides `outside_scope` at zero per cent and the amounts
 * a test asserts stay what they were before HUMAN-QUEUE #73.
 *
 * For tests whose subject is payment, dunning or the document lifecycle —
 * not VAT. Since #73 a customer with no billing address at all gets a
 * document that waits for a tax review and cannot be finalised, which is
 * right in production and beside the point in those tests. Saying "outside
 * scope" out loud is the honest version of what the old zero implied.
 *
 * A business customer with a VERIFIED (non-community) US tax identifier —
 * verified is the correction (PR #104 second review, finding B1, 2026-10-02).
 * `isBusiness` alone used to be enough to skip the Tax engine's
 * independent-evidence gate outside the Union; the owner's decision of
 * 2026-10-01 (HUMAN-QUEUE #46, reopened) closed that, because `isBusiness`
 * means nothing more than "a tax identity was recorded" and
 * `setTaxIdentity()` accepts one unvalidated by design (specifikáció 11.3).
 * An earlier version of this fixture left the identity unverified and leaned
 * on exactly the gap B1 closed.
 *
 * `validated_at` is set here through a raw update rather than a contract
 * method, because there IS no contract method: the confirmation act
 * specifikáció 11.3 promises is not built yet (nothing in the application
 * ever sets this column — see `TaxIdentityRef`'s own docblock). A mandate
 * with an independent evidence country was the other option the review
 * offered; it was NOT the smaller change, because `Payments::acceptMandate()`
 * writes a live mandate this fixture's callers never asked for, and several
 * of them assert on "no usable payment method" or "zero live mandates" for
 * this very customer (`PaymentFlowTest`, `ScaAndMitTest`) — a synthetic
 * mandate they never revoke would make every one of those false. A business
 * identity touches none of that: it lives in `tax_identities`, which Payments
 * never reads.
 */
function untaxed_customer(string $customerId): string
{
    $customers = app(Customers::class);
    $address = $customers->setBillingAddress($customerId, 'US', '10001', 'New York', '1 Main St');
    $identityId = $customers->setTaxIdentity($customerId, 'ein', '12-3456789', 'US');
    $customers->setBillingProfile($customerId, 'HUF', $address, $identityId);

    DB::table('tax_identities')->where('id', $identityId)->update(['validated_at' => now()]);

    return $customerId;
}

/**
 * The customer's provider-side customer, already on file (HUMAN-QUEUE #119),
 * so the first charge does not create one at the provider.
 *
 * For the tests whose faked provider answers a `Http::sequence()`: Laravel
 * asks EVERY stub about every request, so the customer-creating call that
 * `TestCase` answers would still consume the sequence's next answer — and
 * the charge would get the reply meant for the question after it. The same
 * extra request would also break an exact `assertSentCount()`.
 */
function stripe_customer_on_file(string $customerId, string $reference = 'cus_Pr0beCustomer01'): string
{
    DB::table('gateway_customers')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => app(TenantContext::class)->id(),
        'customer_id' => $customerId,
        'provider' => 'stripe',
        'livemode' => false,
        'gateway_reference' => $reference,
        'created_at' => now(),
    ]);

    return $customerId;
}

/**
 * A service client row built directly (bypassing `DatabaseServiceClients::register()`,
 * the same shortcut `ServiceClient::create()` already was throughout this
 * suite) — but EXPLICITLY `active`, now that the model carries no such
 * default of its own (S-c, security review PR #97): the column's own DB
 * default is `pending_ventsso`, and a fixture that wants a client able to
 * authenticate straight away says so here rather than relying on a model
 * attribute silently masking ADR 0003 §2's own rule.
 *
 * @param  array<string, mixed>  $attributes
 */
function active_service_client(array $attributes): ServiceClient
{
    return ServiceClient::create($attributes + ['credential_status' => 'active']);
}

/**
 * Mode-scoped tables created AFTER the U2b isolation migration (2026_11_14),
 * each applying `ModePolicy` in its own migration rather than being converted
 * by that one's frozen list. Read by the two contract tests that compare the
 * frozen list with `ventpay.tenancy.mode_scoped_tables`.
 */
const BORN_MODE_SCOPED = ['notification_settings', 'admin_notifications', 'admin_saved_views', 'admin_exports', 'dunning_dispute_holds', 'customer_credits', 'fx_lots', 'billing_document_recoveries', 'api_request_logs', 'role_limit_usages', 'step_up_challenges', 'merchants', 'merchant_gateway_accounts', 'merchant_onboarding_sessions', 'merchant_customers', 'merchant_mandates', 'merchant_payment_methods', 'merchant_payments', 'merchant_refunds', 'merchant_disputes', 'merchant_payment_links', 'merchant_off_platform_charges', 'tenant_return_urls', 'merchant_invoicer_accounts', 'merchant_fiscal_documents', 'merchant_fiscal_buyers', 'cancellation_requests', 'card_update_links', 'document_links', 'report_exports'];

/*
 * The 7th prohibition, measured (ADR 0012 5.): no PSP name and no provider-
 * shaped id. Used by `tests/Contract/PspNamesDoNotLeakTest.php` on the
 * contract and by the feature tests on their responses.
 */
const PSP_NAMES = ['stripe', 'elavon', 'converge', 'simplepay', 'otp simple', 'novopayment', 'barion', 'adyen', 'braintree', 'paypal'];

/**
 * Provider object-id shapes: a known prefix, an underscore, and a random tail
 * with at least one digit — `in_progress` or `price_list` are words, not ids.
 */
const PSP_ID_PATTERN = '/(?<![A-Za-z0-9])(acct|accs|pk_test|pk_live|sk_test|sk_live|rk_test|rk_live|cs_test|cs_live|pi|seti|cus|pm|pmc|ch|evt|whsec|py|po|re|dp|txn|in|sub|price|prod|card|src|tok|ba|tr)_(?=[A-Za-z0-9]*[0-9])[A-Za-z0-9]{8,}|_secret_+[A-Za-z0-9]{8,}/';

/**
 * Every PSP name or provider-shaped id in a text, with its line.
 *
 * @return list<string>
 */
function psp_leaks(string $text): array
{
    $found = [];

    foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
        $lower = strtolower($line);

        foreach (PSP_NAMES as $name) {
            if (str_contains($lower, $name)) {
                $found[] = ($i + 1).": {$name}";
            }
        }

        if (preg_match(PSP_ID_PATTERN, $line, $m) === 1) {
            $found[] = ($i + 1).": {$m[0]}";
        }
    }

    return $found;
}

/**
 * Connect V5a: a tenant's allowed return origins (`tenant_return_urls`). An
 * empty list refuses every return address, so a test that opens a merchant
 * checkout or a hosted onboarding allows its origins first.
 *
 * @param  list<string>  $origins
 */
function allow_return_origins(string $tenantId, array $origins = ['https://vemoa.test'], ?Mode $mode = null): void
{
    app(TenantContext::class)->runFor(
        $tenantId,
        fn () => app(TenantReturnOrigins::class)->add(array_map(
            fn (string $origin) => ReturnOrigin::parse($origin) ?? throw new InvalidArgumentException($origin),
            $origins,
        )),
        $mode ?? Mode::Test,
    );
}

/**
 * The crypto-core shared library the KAT tests load, or null when this machine
 * has none (a developer checkout, the zero-credentials CI job).
 *
 * The suite is green without it — the Null sealer path is tested everywhere —
 * but a job that is SUPPOSED to have it (the CI quality job fetches the pinned,
 * checksummed release) sets VENTPAY_REQUIRE_CRYPTO_CORE, and then a missing
 * library fails the KAT tests instead of skipping them: a gate that silently
 * stops running is not a gate.
 */
function crypto_core_library(): ?string
{
    $path = getenv('CRYPTO_CORE_LIBRARY');

    return is_string($path) && $path !== '' && is_file($path) ? $path : null;
}

/** Call at the top of a test that needs the real library; returns its path. */
function require_crypto_core(): string
{
    $path = crypto_core_library();

    if ($path !== null) {
        return $path;
    }

    $required = getenv('VENTPAY_REQUIRE_CRYPTO_CORE');

    if (is_string($required) && $required !== '' && $required !== '0') {
        throw new RuntimeException('VENTPAY_REQUIRE_CRYPTO_CORE is set but CRYPTO_CORE_LIBRARY names no file: the known-answer tests would not run.');
    }

    test()->markTestSkipped('No CRYPTO_CORE_LIBRARY here (the Null-sealer tests still run).');
}

/**
 * M7.8b: bind a sealer that keeps the binding property and nothing else, for the
 * tests whose subject is the connector-secret flow and not the cipher (those run in
 * the zero-credentials job too). `available: false` is the empty-ring box.
 */
function bind_in_memory_sealer(bool $available = true): InMemorySecretSealer
{
    $sealer = new InMemorySecretSealer('k1', $available);
    app()->instance(SecretSealer::class, $sealer);

    return $sealer;
}
