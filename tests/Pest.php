<?php

declare(strict_types=1);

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
