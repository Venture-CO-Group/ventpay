<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * The closed catalogue of scopes `/v1` actually checks (`scope:` middleware
 * in `routes/api.php`).
 *
 * Closed on purpose: a `ServiceClients::register()` call naming anything else
 * would create a client holding a permission no route ever consults — a
 * promise the API cannot keep. A new scope is a route added here and in
 * `routes/api.php` together, never one without the other.
 */
enum ServiceScope: string
{
    case SubscriptionsRead = 'subscriptions.read';
    case SubscriptionsWrite = 'subscriptions.write';
    case EntitlementsRead = 'entitlements.read';
    case TokensRead = 'tokens.read';
    case TokensWrite = 'tokens.write';
    // M6.15: using tokens up is not the same grant as giving or selling them.
    case TokensConsume = 'tokens.consume';
    case UsageWrite = 'usage.write';
    case ReportingRead = 'reporting.read';
    case CatalogRead = 'catalog.read';
    case CatalogWrite = 'catalog.write';
    // HUMAN-QUEUE #119: send a customer to the hosted card page.
    case CheckoutWrite = 'checkout.write';
    // Vemoa M3.4 (2026-10-23): a customer's issued invoices and their PDFs.
    case InvoicesRead = 'invoices.read';
    // M7.7 (ADR 0007): handing a customer a public document link is not the
    // same grant as reading the invoice list.
    case InvoicesWrite = 'invoices.write';
    // Connect V2a (ADR 0012, 2026-12-11): the tenant's merchants.
    case MerchantsRead = 'merchants.read';
    case MerchantsWrite = 'merchants.write';
    // Connect V7a (ADR 0012 8.): a merchant's invoicer key is not the same
    // grant as its contact details.
    case MerchantsInvoicerWrite = 'merchants.invoicer.write';
    // Connect V4a (ADR 0012): guest payments to the tenant's merchants.
    case MerchantPaymentsRead = 'merchant_payments.read';
    case MerchantPaymentsWrite = 'merchant_payments.write';
    // Connect V4b (ADR 0012 14. (a)): giving a guest's money back is not the
    // same grant as taking it.
    case MerchantRefundsWrite = 'merchant_refunds.write';
    // ventHub (the customer hub): one customer's licences and spend, in
    // forint. Owner-only: it reads money across every product of the tenant.
    case CustomersRead = 'customers.read';

    public static function isKnown(string $scope): bool
    {
        return self::tryFrom($scope) !== null;
    }

    /**
     * The scopes the owner reserved to themselves (ADR 0003 §2): an admin
     * may grant every other scope, but not the ability to author the
     * catalogue, to read revenue, or to read a customer's spend across every
     * product (`customers.read`, ventHub — the conservative default).
     *
     * @return list<string>
     */
    public static function ownerOnly(): array
    {
        return [self::CatalogWrite->value, self::ReportingRead->value, self::CustomersRead->value];
    }

    /**
     * The scopes a read-only client (`PrefixRole::Reader`) may hold: exactly
     * the `*.read` ones — every route behind one changes nothing a customer
     * owns (`subscriptions.read`'s POST preview computes, it does not write).
     * Derived from the names rather than listed, so a new `*.write` scope is
     * a write the moment it exists, never one somebody forgot to add here.
     *
     * @return list<string>
     */
    public static function readOnly(): array
    {
        return array_values(array_filter(
            self::values(),
            fn (string $scope): bool => str_ends_with($scope, '.read'),
        ));
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
