<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Invoicing\Domain\Invoicing\FiscalExchangeRate;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A complete fiscal request, the short way.
 *
 * It exists because reading the provider's XSD (HUMAN-QUEUE #3) turned four
 * fields into eleven: a buyer needs a postcode, a city and a street, and a
 * line needs its net, its VAT, its gross and its rate, because the provider
 * calculates none of them. Spelling that out at every call site would make
 * each test mostly scaffolding, and the scaffolding would drift.
 *
 * Defaults that add up: 10 000 net, 2 700 VAT, 12 700 gross at 27% — the same
 * numbers the golden ledger fixtures use, so a figure appearing in two places
 * means the same thing in both.
 */
trait BuildsFiscalRequests
{
    protected function fiscalBuyer(string $name = 'Teszt Kft.'): FiscalParty
    {
        return new FiscalParty(
            name: $name,
            postalCode: '1114',
            city: 'Budapest',
            street: 'Bartók Béla út 1.',
            country: 'HU',
        );
    }

    protected function fiscalAmounts(int $gross = 12_700, int $vat = 2_700, string $currency = 'HUF'): FiscalAmounts
    {
        $money = new Currency($currency, $currency === 'HUF' ? 0 : 2);

        return new FiscalAmounts(
            net: Money::of($gross - $vat, $money),
            vat: Money::of($vat, $money),
            gross: Money::of($gross, $money),
            rate: '27',
        );
    }

    /** A quotation as the Fx module hands it over: 400 forint for one unit. */
    protected function fiscalExchangeRate(string $rate = '400.000000'): FiscalExchangeRate
    {
        return FiscalExchangeRate::of(new AppliedRate('00000000-0000-4000-8000-000000000001', 'EUR', $rate, 1, '2026-04-10'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function fiscalInvoiceRequest(array $overrides = []): IssueInvoiceRequest
    {
        $amounts = $overrides['amounts'] ?? $this->fiscalAmounts();

        return new IssueInvoiceRequest(
            documentReference: $overrides['documentReference'] ?? 'BD-1',
            buyer: $overrides['buyer'] ?? $this->fiscalBuyer(),
            amounts: $amounts,
            fulfilmentDate: $overrides['fulfilmentDate'] ?? '2026-04-10',
            dueDate: $overrides['dueDate'] ?? '2026-04-10',
            paymentMethod: $overrides['paymentMethod'] ?? 'Bankkártya',
            language: $overrides['language'] ?? 'hu',
            idempotencyKey: $overrides['idempotencyKey'] ?? 'inv-abc123',
            taxReference: $overrides['taxReference'] ?? null,
            outsideHungarianVat: $overrides['outsideHungarianVat'] ?? false,
            lineDescription: $overrides['lineDescription'] ?? null,
            remark: $overrides['remark'] ?? null,
            exchangeRate: array_key_exists('exchangeRate', $overrides)
                ? $overrides['exchangeRate']
                : ($amounts->gross->currency->code === 'HUF' ? null : $this->fiscalExchangeRate()),
        );
    }
}
