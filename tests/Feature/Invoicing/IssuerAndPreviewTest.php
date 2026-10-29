<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\InvoicePreviews;
use App\Modules\Invoicing\Domain\Contracts\Issuers;
use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Infrastructure\NullInvoicer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A számlakibocsátó (többcéges modell, config/issuers/) és a Null invoicer
 * előnézete: teszt módban a „kiállítandó" számla a ventPay-ben marad,
 * kibocsátóval és áfakezeléssel, a Számlázz.hu hívása nélkül.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'ventmail-test', 'name' => 'ventMail (TEST)', 'timezone' => 'Europe/Budapest']);
});

function preview_request(string $key = 'doc-1:issue', ?string $taxNumber = null, string $country = 'HU', string $rate = '27', bool $outside = false): IssueInvoiceRequest
{
    $huf = new Currency('HUF', 0);

    return new IssueInvoiceRequest(
        documentReference: 'doc-1',
        buyer: new FiscalParty('Példa Vevő Kft.', '1011', 'Budapest', 'Fő utca 1.', $country, taxNumber: $taxNumber),
        amounts: new FiscalAmounts(Money::of(10_000, $huf), Money::of($rate === '27' ? 2_700 : 0, $huf), Money::of($rate === '27' ? 12_700 : 10_000, $huf), $rate),
        fulfilmentDate: '2026-10-12',
        dueDate: '2026-10-20',
        paymentMethod: 'card',
        language: 'hu',
        idempotencyKey: $key,
        outsideHungarianVat: $outside,
    );
}

it('az alapértelmezett kibocsátó a Venture CO Group Kft. (D4, 2026-10-28) — minden cégadat kitöltve (#111, 2026-10-28)', function () {
    $issuer = app(Issuers::class)->forTenant('barki');

    expect($issuer->key)->toBe('venture-co-group')
        ->and($issuer->name)->toBe('Venture CO Group Kft.')
        ->and($issuer->taxNumber)->toBe('32687062-1-41')
        ->and(config('issuers.venture-co-group.eu_vat_number'))->toBe('HU32687062')
        ->and(config('issuers.venture-co-group.bank_account'))->toBe('12072552-02017439-00100003')
        ->and($issuer->missing())->toBe([]);
});

it('a kitöltetlen cégadatokat felsorolja, nem találja ki', function () {
    config()->set('issuers.felig-kitoltott', [
        'name' => 'Félig Kft.', 'address' => ['postal_code' => '<KITÖLTENDŐ>', 'city' => 'Budapest', 'street' => '', 'country' => 'HU'],
        'tax_number' => '<KITÖLTENDŐ>', 'eu_vat_number' => null, 'company_registration_number' => '01-09-111111', 'bank_account' => '<KITÖLTENDŐ>',
    ]);
    config()->set('ventpay.invoicing.default_issuer', 'felig-kitoltott');

    expect(app(Issuers::class)->forTenant('barki')->missing())
        ->toBe(['address.postal_code', 'address.street', 'tax_number', 'eu_vat_number', 'bank_account']);
});

it('a modell többcéges: egy bérlő saját kibocsátót kaphat', function () {
    config()->set('issuers.masik-ceg', [
        'name' => 'Másik Cég Kft.', 'address' => ['postal_code' => '1111', 'city' => 'Budapest', 'street' => 'Utca 2.', 'country' => 'HU'],
        'tax_number' => '11111111-2-41', 'eu_vat_number' => 'HU11111111', 'company_registration_number' => '01-09-111111', 'bank_account' => 'HU00 PELDA SZAMLA',
    ]);
    config()->set('ventpay.invoicing.tenant_issuers', [$this->tenant->id => 'masik-ceg']);

    $issuer = app(Issuers::class)->forTenant($this->tenant->id);

    expect($issuer->name)->toBe('Másik Cég Kft.')->and($issuer->missing())->toBe([])
        ->and(app(Issuers::class)->forTenant('mas')->key)->toBe('venture-co-group');
});

it('nem létező kibocsátóra hivatkozó konfiguráció hangos hiba', function () {
    config()->set('ventpay.invoicing.default_issuer', 'nincs-ilyen');

    app(Issuers::class)->forTenant('barki');
})->throws(InvalidArgumentException::class);

it('a Null invoicer előnézetet tárol: kibocsátó, belföldi 27%, nem fiskális', function () {
    $result = app(TenantContext::class)->runFor($this->tenant->id, fn () => app(NullInvoicer::class)->issue(preview_request()), Mode::Test);

    $preview = app(TenantContext::class)->runFor($this->tenant->id, fn () => app(InvoicePreviews::class)->latest(1)[0], Mode::Test);

    expect($result->isFiscal)->toBeFalse()
        ->and($preview['null_label'])->toBe($result->number)
        ->and($preview['issuer']['name'])->toBe('Venture CO Group Kft.')
        // A bankszámlaszám és a közösségi adószám a tulajdonostól (2026-10-28, #111).
        ->and($preview['issuer']['missing'])->toBe([])
        ->and($preview['issuer']['tax_number'])->toBe('32687062-1-41')
        ->and($preview['vat']['treatment'])->toBe('domestic')
        ->and($preview['vat']['rate'])->toBe('27')
        ->and($preview['amounts']['gross'])->toEqual(['amount_minor' => 12_700, 'currency' => 'HUF'])
        ->and($preview['is_fiscal'])->toBeFalse();
});

it('fordított adózású EU B2B előnézet: 0%, a vevő adószáma megvan', function () {
    app(TenantContext::class)->runFor($this->tenant->id, fn () => app(NullInvoicer::class)->issue(preview_request(taxNumber: 'DE123456789', country: 'DE', rate: 'AAM', outside: true)), Mode::Test);

    $preview = app(TenantContext::class)->runFor($this->tenant->id, fn () => app(InvoicePreviews::class)->latest(1)[0], Mode::Test);

    expect($preview['vat']['rate'])->toBe('AAM')
        ->and($preview['vat']['treatment'])->toBe('outside_hungarian_vat')
        ->and($preview['buyer'])->toEqual(['country' => 'DE', 'has_tax_number' => true]);
});

it('az előnézet nem tárol személyes adatot a vevőről (név, cím)', function () {
    $raw = (string) app(TenantContext::class)->runFor($this->tenant->id, function () {
        app(NullInvoicer::class)->issue(preview_request());

        return DB::table('invoice_previews')->value('payload');
    }, Mode::Test);

    expect($raw)->not->toBe('');

    expect($raw)->not->toContain('Példa Vevő')->not->toContain('Fő utca');
});

it('ugyanaz az idempotencia-kulcs egy előnézetet ad, nem kettőt', function () {
    $count = app(TenantContext::class)->runFor($this->tenant->id, function () {
        app(NullInvoicer::class)->issue(preview_request());
        app(NullInvoicer::class)->issue(preview_request());

        return DB::table('invoice_previews')->count();
    }, Mode::Test);

    expect($count)->toBe(1);
});

it('az előnézet bérlőhöz kötött (RLS): más bérlő nem látja', function () {
    $other = Tenant::create(['slug' => 'masik', 'name' => 'Másik', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($this->tenant->id, fn () => app(NullInvoicer::class)->issue(preview_request()), Mode::Test);

    expect(app(TenantContext::class)->runFor($other->id, fn () => app(InvoicePreviews::class)->latest(10), Mode::Test))->toBe([]);
});

it('a Venture CO Scribers Kft. adatai megmaradtak, és bérlőhöz rendelhető (HUMAN-QUEUE #111)', function () {
    config()->set('ventpay.invoicing.tenant_issuers', [$this->tenant->id => 'venture-co-scribers']);
    $issuer = app(Issuers::class)->forTenant($this->tenant->id);

    expect($issuer->missing())->toBe([])
        ->and($issuer->euVatNumber)->toBe('HU28973940')
        ->and($issuer->address['city'])->toBe('Őrbottyán');
});
