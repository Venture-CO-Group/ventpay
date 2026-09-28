<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Domain\Documents\DocumentSource;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\TokenPackageNotSellable;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Egyszeri bizonylat token-csomagra (M6.4b PR 3).
 *
 * A csomag egycélú utalvány: az ÁFA a vásárláskor, a csomag adókulcs-FAJTÁJA
 * szerint keletkezik, és a Tax modul dönt róla. A bizonylat nem előfizetéshez
 * tartozik; az időszaka a teljesítés napja. A véglegesítés a
 * `billing_document.finalized`-ot `ledger_scope: token_package` jelzéssel írja,
 * és mellé — ugyanabban a tranzakcióban — a `token_package.purchased`-ot, a
 * sor pillanatképéből.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-20T22:30:00Z')); // Budapesten (CEST) már 21-e, 00:30

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->loadTaxRate('HU', 'standard', 2_700);

    $customers = app(Customers::class);
    $this->customerId = $customers->create('Vevő Kft.')->id;
    $address = $customers->setBillingAddress($this->customerId, 'HU', '1051', 'Budapest', 'Fő utca 1.');
    $customers->setBillingProfile($this->customerId, 'HUF', $address);

    $packages = app(TokenPackages::class);
    $this->package = $packages->publish(
        $packages->create('ventsign', 'signatures-100', '100 aláírás', 100, 365, 'standard', Money::of(50_000, new Currency('HUF', 0)))->id
    );

    $this->documents = app(TokenPackageDocuments::class);
});

afterEach(fn () => Carbon::setTestNow());

function token_outbox(string $name): array
{
    return DB::table('outbox_events')->where('name', $name)->orderBy('created_at')->get()
        ->map(fn (object $row): array => json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR))
        ->all();
}

it('a csomagból draft bizonylat lesz, a Tax modul döntésével, a csomag fajtája szerint', function () {
    $document = $this->documents->open((string) Str::uuid(), $this->customerId, $this->package);

    expect($document->status)->toBe(DocumentStatus::Draft)
        ->and($document->source)->toBe(DocumentSource::TokenPackage)
        ->and($document->subscriptionId)->toBeNull()
        ->and($document->subtotal->amountMinor)->toBe(50_000)
        ->and($document->tax->amountMinor)->toBe(13_500)
        ->and($document->total->amountMinor)->toBe(63_500);

    $line = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->first();

    // A sor pillanatkép: a publikált csomag tulajdonosi törléssel eltűnhet, a
    // bizonylatnak akkor is tudnia kell, mit adott el.
    expect($line->kind)->toBe('token_package')
        ->and($line->token_package_id)->toBe($this->package->id)
        ->and((int) $line->token_count)->toBe(100)
        ->and((int) $line->token_expires_after_days)->toBe(365)
        ->and((int) $line->amount_minor)->toBe(50_000)
        ->and((int) $line->tax_amount_minor)->toBe(13_500);

    expect(app(TaxDeterminations::class)->forDocument($document->id))->not->toBeNull();

    // Az időszak a teljesítés NAPJA a bérlő zónájában: Budapesten már
    // október 21. van, UTC-ben még 20. A számla teljesítési dátuma ebből jön.
    expect($document->periodStart->toIso8601String())->toBe('2026-10-20T22:30:00+00:00')
        ->and($document->periodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())->toBe('2026-10-22 00:00:00');
});

it('ugyanazzal az azonosítóval másodszor ugyanazt a bizonylatot adja — nem nyit újat', function () {
    $id = (string) Str::uuid();

    $first = $this->documents->open($id, $this->customerId, $this->package);
    $second = $this->documents->open($id, $this->customerId, $this->package);

    expect($second->id)->toBe($first->id)
        ->and(DB::table('billing_documents')->where('id', $id)->count())->toBe(1)
        ->and(DB::table('billing_document_lines')->where('billing_document_id', $id)->count())->toBe(1);
});

it('ugyanaz az azonosító más vevővel vagy csomaggal hiba, nem csendes siker', function () {
    $id = (string) Str::uuid();
    $this->documents->open($id, $this->customerId, $this->package);

    $other = app(Customers::class)->create('Más Kft.')->id;

    expect(fn () => $this->documents->open($id, $other, $this->package))->toThrow(InvalidArgumentException::class);
});

it('piszkozat vagy kivezetett csomag nem adható el', function () {
    $packages = app(TokenPackages::class);
    $draft = $packages->create('ventsign', 'signatures-500', '500 aláírás', 500, null, 'standard', Money::of(200_000, new Currency('HUF', 0)));

    expect(fn () => $this->documents->open((string) Str::uuid(), $this->customerId, $draft))->toThrow(TokenPackageNotSellable::class);

    $retired = $packages->deactivate($this->package->id);

    expect(fn () => $this->documents->open((string) Str::uuid(), $this->customerId, $retired))->toThrow(TokenPackageNotSellable::class);
});

it('a felülvizsgálatra váró adónál a bizonylat draft marad, adó nélkül, és nem véglegesíthető', function () {
    // Cím nélküli vevő: a motor nem talál ki teljesítési helyet.
    $nowhere = app(Customers::class)->create('Cím Nélkül')->id;

    $document = $this->documents->open((string) Str::uuid(), $nowhere, $this->package);

    expect($document->status)->toBe(DocumentStatus::Draft)
        ->and($document->tax->amountMinor)->toBe(0)
        ->and(DB::table('billing_documents')->where('id', $document->id)->value('tax_review_reason'))->not->toBeNull();

    expect(fn () => app(BillingDocuments::class)->finalize($document->id))->toThrow(InvalidArgumentException::class);
});

it('az elfelejtett vevőnek nem nyitható bizonylat', function () {
    DB::table('customers')->where('id', $this->customerId)->update(['forgotten_at' => now()]);

    expect(fn () => $this->documents->open((string) Str::uuid(), $this->customerId, $this->package))->toThrow(InvalidArgumentException::class);
});

it('a véglegesítés ledger_scope-pal írja a finalized-ot, és mellé a token_package.purchased-ot', function () {
    $document = $this->documents->open((string) Str::uuid(), $this->customerId, $this->package);

    app(BillingDocuments::class)->finalize($document->id);

    [$finalized] = token_outbox('billing_document.finalized');
    [$purchased] = token_outbox('token_package.purchased');

    expect($finalized['ledger_scope'])->toBe('token_package')
        ->and($finalized['subscription_id'])->toBeNull()
        ->and($purchased)->toMatchArray([
            'billing_document_id' => $document->id,
            'package_id' => $this->package->id,
            'customer_id' => $this->customerId,
            'product_key' => 'ventsign',
            'token_count' => 100,
            'expires_after_days' => 365,
            'total_minor' => 63_500,
            'tax_minor' => 13_500,
            'currency' => 'HUF',
        ]);

    // Determinisztikus azonosító: egy visszajátszás nem könyvel kétszer.
    $ids = DB::table('outbox_events')->where('name', 'token_package.purchased')->pluck('id')->all();
    expect($ids)->toHaveCount(1);
});

it('a fizetetlen token-bizonylat érvényteleníthető: a void ledger_scope-pal, mellé a token_package.voided', function () {
    $document = $this->documents->open((string) Str::uuid(), $this->customerId, $this->package);
    app(BillingDocuments::class)->finalize($document->id);
    app(BillingDocuments::class)->void($document->id, 'customer_abandoned');

    [$voided] = token_outbox('billing_document.voided');
    [$tokenVoided] = token_outbox('token_package.voided');

    expect($voided['ledger_scope'])->toBe('token_package')
        ->and($tokenVoided)->toMatchArray([
            'billing_document_id' => $document->id,
            'package_id' => $this->package->id,
            'ledger_outstanding_minor' => 63_500,
            'ledger_outstanding_tax_minor' => 13_500,
            'currency' => 'HUF',
        ]);
});

it('token-bizonylaton nincs leírás, ÁFA-visszafordítás és (még) jóváírás', function (string $operation) {
    $document = $this->documents->open((string) Str::uuid(), $this->customerId, $this->package);
    $billing = app(BillingDocuments::class);
    $billing->finalize($document->id);

    // 5.4-es döntés: leírás helyett void. A jóváírás a fel nem használt
    // értékre korlátozva a PR 6-ban jön.
    $call = match ($operation) {
        'writeOff' => fn () => $billing->writeOff($document->id, 'dunning:uncollectible'),
        'reverseVat' => fn () => $billing->reverseVat($document->id, 'ok', 'operator'),
        'credit' => fn () => $billing->credit($document->id, Money::of(1_000, new Currency('HUF', 0)), 'ok', (string) Str::uuid()),
    };

    expect($call)->toThrow(InvalidArgumentException::class);
})->with(['writeOff', 'reverseVat', 'credit']);

it('az adatbázis tartja a forrás és az előfizetés összefüggését', function () {
    $document = $this->documents->open((string) Str::uuid(), $this->customerId, $this->package);

    $refused = function (Closure $write): void {
        try {
            DB::transaction($write);
        } catch (QueryException $e) {
            expect($e->getCode())->toBeIn(['23514', 'P0001']);

            return;
        }

        test()->fail('Az adatbázis elfogadta.');
    };

    // Előfizetéses bizonylat előfizetés nélkül nem létezhet.
    $refused(fn () => DB::table('billing_documents')->where('id', $document->id)->update(['source' => 'subscription']));
    // A forrás és az adókulcs-fajta a draftnál sem írható át.
    $refused(fn () => DB::table('billing_documents')->where('id', $document->id)->update(['tax_rate_kind' => 'reduced']));
    // Token-sor csomag nélkül nem létezhet.
    $refused(fn () => DB::table('billing_document_lines')->where('billing_document_id', $document->id)->update(['token_count' => null]));
});
