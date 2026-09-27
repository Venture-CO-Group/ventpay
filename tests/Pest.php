<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Contract', 'Golden', 'Unit');

/**
 * The seventeen ventPay modules. Adding an eighteenth is a specification change,
 * not an implementation detail — see docs/ventpay-specifikacio.md chapter 5.
 *
 * @return list<string>
 */
function ventpay_modules(): array
{
    return [
        'Platform', 'Identity', 'Customers', 'Catalog', 'Subscriptions', 'Metering',
        'Billing', 'Tax', 'Payments', 'Invoicing', 'Ledger', 'Dunning', 'Fx',
        'Entitlements', 'Webhooks', 'Reporting', 'Admin',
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
 */
function untaxed_customer(string $customerId): string
{
    $customers = app(Customers::class);
    $address = $customers->setBillingAddress($customerId, 'US', '10001', 'New York', '1 Main St');
    $customers->setBillingProfile($customerId, 'HUF', $address);

    return $customerId;
}
