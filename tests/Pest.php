<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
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
 * A business customer, with a (non-community) US tax identifier — not
 * because any test here cares about B2B, but because the owner's decision of
 * 2026-10-01 (HUMAN-QUEUE #46, reopened) now asks a non-Union CONSUMER for a
 * piece of evidence independent of the billing address before deciding
 * `outside_scope` at all; a bare declaration goes to review instead. That
 * gate names a consumer and leaves a business customer's own rules alone, so
 * marking this fixture a business keeps it exactly what its name says — a
 * customer tax does not concern — without wiring a payment mandate into every
 * one of its callers just to manufacture independent evidence they have no
 * other use for.
 */
function untaxed_customer(string $customerId): string
{
    $customers = app(Customers::class);
    $address = $customers->setBillingAddress($customerId, 'US', '10001', 'New York', '1 Main St');
    $identity = $customers->setTaxIdentity($customerId, 'ein', '12-3456789', 'US');
    $customers->setBillingProfile($customerId, 'HUF', $address, $identity);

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
