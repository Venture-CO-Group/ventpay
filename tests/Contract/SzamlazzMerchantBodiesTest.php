<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
use App\Modules\Invoicing\Domain\Invoicing\InvoiceRole;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantTaxTreatment;
use App\Modules\Invoicing\Infrastructure\SzamlazzHuInvoicer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Connect V7b: a merchant saját fiókjából kiállított bizonylatok kérés-törzse —
 * előlegszámla, végszámla, alanyi adómentes számla, az előleg helyesbítője, a
 * lezáró végszámla NÖVELŐ helyesbítője (v1.38.1, pozitív tétel) —
 * BITRE (aranyminta a `tests/Golden/szamlazz/merchant-*.xml` alatt: 14. tiltás,
 * külön review nélkül nem igazítható a kódhoz) ÉS érvényesen a szolgáltató
 * sémája szerint. A fiók a merchanté: `forMerchantKey()`, nem az üzembe állított kulcs.
 */
beforeEach(function () {
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'a-telepites-kulcsa-NEM-ez');

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($tenant->id, Mode::Live);

    Http::preventStrayRequests();
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz xmlns="http://www.szamlazz.hu/xmlszamlavalasz"><sikeres>true</sikeres><szamlaszam>ANNA-2026-1</szamlaszam><szamlanetto>10000</szamlanetto><szamlabrutto>12700</szamlabrutto></xmlszamlavalasz>',
        200,
        ['szlahu_szamlaszam' => 'ANNA-2026-1', 'szlahu_id' => '555'],
    )]);
});

function mb_sent_xml(): string
{
    $body = '';
    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = (string) $request->body();

        return true;
    });

    $start = (int) strpos($body, '<?xml');

    return substr($body, $start, (int) strrpos($body, '>') - $start + 1);
}

function mb_golden(string $name): string
{
    $path = base_path("tests/Golden/szamlazz/{$name}.xml");
    expect(is_file($path))->toBeTrue("Missing golden snapshot {$path}");

    return rtrim((string) file_get_contents($path), "\n");
}

function mb_valid(string $xml): bool
{
    $previous = libxml_use_internal_errors(true);
    $document = new DOMDocument;
    $document->loadXML($xml);
    $valid = $document->schemaValidate(base_path('tests/Fixtures/szamlazz-xsd/xmlszamla.xsd'));
    $errors = implode("\n", array_map(fn (LibXMLError $e): string => trim($e->message).' (sor '.$e->line.')', libxml_get_errors()));
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    expect($valid)->toBeTrue($errors);

    return true;
}

function mb_invoicer(): SzamlazzHuInvoicer
{
    return app(SzamlazzHuInvoicer::class)->forMerchantKey('merchant-agent-kulcs');
}

function mb_amounts(int $gross, int $vat, string $rate): FiscalAmounts
{
    $huf = new Currency('HUF', 0);

    return new FiscalAmounts(Money::of($gross - $vat, $huf), Money::of($vat, $huf), Money::of($gross, $huf), $rate);
}

function mb_request(InvoiceRole $role, FiscalAmounts $amounts, array $extra = []): IssueInvoiceRequest
{
    return new IssueInvoiceRequest(
        documentReference: $extra['reference'] ?? 'mfd-1',
        buyer: new FiscalParty('Vendég Vera', '1114', 'Budapest', 'Bartók Béla út 1.', 'HU', email: $extra['email'] ?? null),
        amounts: $amounts,
        fulfilmentDate: '2026-12-12',
        dueDate: '2026-12-12',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        idempotencyKey: $extra['reference'] ?? 'mfd-1',
        taxReference: $extra['note'] ?? null,
        lineDescription: $extra['line'] ?? null,
        role: $role,
        advanceNumber: $extra['advance'] ?? null,
        numberPrefix: $extra['prefix'] ?? null,
        sendEmail: $extra['sendEmail'] ?? false,
        paid: true,
    );
}

it('előlegszámla: elolegszamla=true, fizetve, a merchant saját előtagja, a merchant kulcsa megy', function () {
    mb_invoicer()->issue(mb_request(InvoiceRole::Advance, mb_amounts(12_700, 2_700, '27'), ['line' => 'Előleg', 'prefix' => 'ANNA']));

    $xml = mb_sent_xml();

    expect($xml)->toBe(mb_golden('merchant-advance-invoice'))
        ->and($xml)->not->toContain('a-telepites-kulcsa-NEM-ez')
        ->and(mb_valid($xml))->toBeTrue();
});

it('végszámla: vegszamla=true és az előlegszámla számlaszáma, a teljes ár tételével', function () {
    mb_invoicer()->issue(mb_request(InvoiceRole::Final, mb_amounts(25_400, 5_400, '27'), ['reference' => 'mfd-2', 'advance' => 'ANNA-2026-1', 'prefix' => 'ANNA']));

    $xml = mb_sent_xml();

    expect($xml)->toBe(mb_golden('merchant-final-invoice'))
        ->and(mb_valid($xml))->toBeTrue();
});

it('alanyi adómentes számla: AAM kulcs, nulla áfa, a kötelező szöveg a megjegyzésben (a konfigurációból jön)', function () {
    mb_invoicer()->issue(mb_request(InvoiceRole::Standard, mb_amounts(10_000, 0, 'AAM'), [
        'reference' => 'mfd-3',
        'line' => 'Szolgáltatás',
        'note' => 'Alanyi adómentes (konfigurált szöveg)',
        'email' => 'vera@example.test',
        'sendEmail' => true,
    ]));

    $xml = mb_sent_xml();

    expect($xml)->toBe(mb_golden('merchant-exempt-invoice'))
        ->and(mb_valid($xml))->toBeTrue();
});

it('az előleg helyesbítője: negatív tétel, a hivatkozott számlaszám, az előtag', function () {
    mb_invoicer()->correct(new CorrectionRequest(
        number: 'ANNA-2026-1',
        reason: 'Részleges visszatérítés',
        amounts: mb_amounts(5_000, 1_063, '27'),
        buyer: new FiscalParty('Vendég Vera', '1114', 'Budapest', 'Bartók Béla út 1.', 'HU'),
        fulfilmentDate: '2026-12-12',
        dueDate: '2026-12-12',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        documentReference: 'mfd-4',
        idempotencyKey: 'mfd-4',
        numberPrefix: 'ANNA',
    ));

    $xml = mb_sent_xml();

    expect($xml)->toBe(mb_golden('merchant-advance-correction'))
        ->and(mb_valid($xml))->toBeTrue();
});

it('a platform saját számlájának törzse a bővítéstől nem változik: nincs szerep, előtag, fizetve, e-mail', function () {
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'teszt-agent-kulcs');
    app(TenantContext::class)->forget();
    $tenant = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($tenant->id, Mode::Live);
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.live.invoicing', true);

    app(SzamlazzHuInvoicer::class)->issue(new IssueInvoiceRequest(
        documentReference: 'BD-1',
        buyer: new FiscalParty('Teszt Kft.', '1114', 'Budapest', 'Bartók Béla út 1.', 'HU'),
        amounts: mb_amounts(12_700, 2_700, '27'),
        fulfilmentDate: '2026-04-10',
        dueDate: '2026-04-10',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        idempotencyKey: 'inv-abc123',
    ));

    $xml = mb_sent_xml();

    expect($xml)->not->toContain('elolegszamla')->not->toContain('vegszamla')->not->toContain('fizetve')
        ->not->toContain('sendEmail')->not->toContain('szamlaszamElotag');
});

it('v1.36.0: a két magyar kedvezményes kulcs az ÁFA-kulcs mezőben "5" és "18" — a táblabeli bázispontból, sémának megfelelően (új aranyminta nélkül)', function (int $bps, int $gross, string $word, int $net, int $vat) {
    $amounts = MerchantTaxTreatment::rated($bps, 'rate-row-id')->amountsFor(Money::of($gross, new Currency('HUF', 0)));

    mb_invoicer()->issue(mb_request(InvoiceRole::Standard, $amounts, ['reference' => 'mfd-r'.$bps, 'line' => 'Szolgáltatás']));

    $xml = mb_sent_xml();

    expect($amounts->rate)->toBe($word)
        ->and($xml)->toContain("<afakulcs>{$word}</afakulcs>")
        ->and($xml)->toContain("<nettoErtek>{$net}</nettoErtek>")
        ->and($xml)->toContain("<afaErtek>{$vat}</afaErtek>")
        ->and($xml)->toContain("<bruttoErtek>{$gross}</bruttoErtek>")
        ->and(mb_valid($xml))->toBeTrue();
})->with([
    '5%' => [500, 10_500, '5', 10_000, 500],
    '18%' => [1_800, 11_800, '18', 10_000, 1_800],
]);

it('v1.38.1: a lezáró végszámla NÖVELŐ helyesbítője (hátralék a lezárás után): pozitív tétel, a végszámla száma, az előtag — ÚJ aranyminta', function () {
    mb_invoicer()->correct(new CorrectionRequest(
        number: 'ANNA-2026-2',
        reason: 'Szolgáltatás',
        amounts: mb_amounts(2_000, 425, '27'),
        buyer: new FiscalParty('Vendég Vera', '1114', 'Budapest', 'Bartók Béla út 1.', 'HU'),
        fulfilmentDate: '2026-12-25',
        dueDate: '2026-12-25',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        documentReference: 'mfd-5',
        idempotencyKey: 'mfd-5',
        numberPrefix: 'ANNA',
        increases: true,
    ));

    $xml = mb_sent_xml();

    expect($xml)->toBe(mb_golden('merchant-final-increase-correction'))
        ->and($xml)->not->toContain('<bruttoErtek>-')
        ->and(mb_valid($xml))->toBeTrue();
});
