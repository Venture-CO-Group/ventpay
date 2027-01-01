<?php

declare(strict_types=1);

use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Az eurós token-csomag teljes útja (M6.14): rendelés → fizetés → tárca →
 * fogyasztás → a maradék jóváírása, a valódi modulokon át. Az eseményeket a
 * termelőik adják, nem a teszt — a főkönyv azt könyveli, ami tényleg kimegy.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-10-21T08:00:00Z'));
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->loadTaxRate('HU', 'standard', 2_700);

    foreach (['2026-10-21' => '400', '2026-10-28' => '410'] as $date => $rate) {
        DB::table('fx_rates')->insert([
            'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $date,
            'source' => 'mnb', 'fetched_at' => $date.'T09:20:00Z', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $customers = app(Customers::class);
    $this->customerId = $customers->create('Vevő Kft.')->id;
    $address = $customers->setBillingAddress($this->customerId, 'HU', '1051', 'Budapest', 'Fő utca 1.');
    $customers->setBillingProfile($this->customerId, 'EUR', $address);

    $packages = app(TokenPackages::class);
    $package = $packages->publish($packages->create('ventstudio', 'credits-100', '100 credits', 100, null, 'standard', Money::of(1_000, new Currency('EUR', 2)))->id);

    $this->documentId = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $this->customerId, $package->id)->id;
    $this->billing = app(BillingDocuments::class);
    $this->orders = app(TokenPackageOrders::class);
    $this->tokens = app(TokenWallets::class);

    $this->book = function (): void {
        foreach (DB::table('outbox_events')->orderBy('sequence')->get() as $row) {
            app(PostLedgerEntries::class)->handle(new OutboxEvent(
                name: (string) $row->name,
                payload: json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR),
                id: (string) $row->id,
                tenantId: $this->tenant->id,
            ));
            DB::table('outbox_events')->where('id', $row->id)->update(['published_at' => now()]);
        }
    };
    $this->balance = fn (string $account, string $currency): int => (int) DB::table('journal_lines')
        ->where('account_code', $account)->where('currency', $currency)->sum(DB::raw('debit_minor - credit_minor'));
    $this->huf = fn (string $account): int => (int) DB::table('journal_lines')->where('account_code', $account)
        ->sum(DB::raw('case when debit_minor > 0 then huf_amount_minor else -huf_amount_minor end'));
});

afterEach(fn () => Carbon::setTestNow());

it('a rendelés euróban véglegesül, a Tax modul adójával, egy kerekítéssel', function () {
    $this->billing->finalize($this->documentId);
    $document = $this->billing->find($this->documentId);

    expect($document->total->currency->code)->toBe('EUR')
        ->and($document->total->amountMinor)->toBe(1_270)
        ->and($document->tax->amountMinor)->toBe(270);
});

it('részfogyasztás után a maradék jóváírása: a 2300 euróban és forintban is nullára zárul', function () {
    $this->billing->finalize($this->documentId);
    $this->billing->markPaid($this->documentId, 'pay-1');
    $this->orders->creditTokens($this->documentId);

    Carbon::setTestNow(Carbon::parse('2026-10-28T10:00:00Z'));
    $this->tokens->consume($this->tokens->walletFor($this->customerId, 'ventstudio')->id, 30, 'gen-1');
    $credit = $this->orders->creditUnspent($this->documentId, 'Lemondás.', 'refund-1');

    expect($credit->net->amountMinor)->toBe(700)
        ->and($credit->tax->amountMinor)->toBe(189)
        ->and($credit->gross->currency->code)->toBe('EUR');

    ($this->book)();

    expect(($this->balance)('2300', 'EUR'))->toBe(0)
        ->and(($this->balance)('4200', 'EUR'))->toBe(-300)
        ->and(($this->balance)('2100', 'EUR'))->toBe(-81)
        // 10,00 EUR × 400 = 4 000 Ft nettó: 1 200 felszabadult, 2 800 állt;
        // a jóváírás 410-en 2 870-et vett le, a 70 Ft realizált veszteség.
        ->and(($this->huf)('2300'))->toBe(0)
        ->and(($this->huf)('4200'))->toBe(-1_200)
        ->and(($this->huf)('5400'))->toBe(70);
});

it('a fizetetlen rendelés érvénytelenítése mindent nullára visz, elmozdult árfolyamon is', function () {
    $this->billing->finalize($this->documentId);
    Carbon::setTestNow(Carbon::parse('2026-10-28T10:00:00Z'));
    $this->billing->void($this->documentId, 'A vevő elállt.');
    ($this->book)();

    // Nem azért nulla, mert semmi nem könyvelődött: az eladás és a
    // visszavonása is ott áll.
    expect(DB::table('journal_entries')->whereNotNull('source_event_id')->count())->toBe(2)
        ->and((int) DB::table('journal_lines')->where('account_code', '2300')->sum('credit_minor'))->toBe(1_000);

    foreach (['1200', '2300', '2100', '4800', '5400'] as $account) {
        expect(($this->huf)($account))->toBe(0, $account);
    }
});
