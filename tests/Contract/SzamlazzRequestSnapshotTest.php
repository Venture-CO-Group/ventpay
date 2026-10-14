<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsFiscalRequests;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, BuildsFiscalRequests::class);

/**
 * A Számlázz.hu Agent kérés XML-je, BITRE: snapshot a `tests/Golden/szamlazz/`
 * alatt (deploy-test-mode). Az XSD-teszt azt méri, hogy a törzs ÉRVÉNYES; ez
 * azt, hogy NEM VÁLTOZOTT. Teszt módban a NullInvoicer fut, a Számlázz.hu-t
 * senki nem hívja — az első éles számláig ez az egyetlen, ami észreveszi, ha
 * egy refaktor csendben átírja, mit küldenénk.
 *
 * A snapshot aranyminta (14. tiltás): a kódhoz igazítva módosítani csak külön
 * review-val szabad. Nincs automatikus frissítő mód.
 */
beforeEach(function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'teszt-agent-kulcs');

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($tenant->id, Mode::Live);

    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz xmlns="http://www.szamlazz.hu/xmlszamlavalasz"><sikeres>true</sikeres><szamlaszam>2026-A-1</szamlaszam><szamlanetto>10000</szamlanetto><szamlabrutto>12700</szamlabrutto></xmlszamlavalasz>',
        200,
        ['szlahu_szamlaszam' => '2026-A-1', 'szlahu_id' => '123'],
    )]);
});

function captured_xml(): string
{
    $body = '';
    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = (string) $request->body();

        return true;
    });

    $start = (int) strpos($body, '<?xml');
    $end = (int) strrpos($body, '>');

    return substr($body, $start, $end - $start + 1);
}

function golden_xml(string $name): string
{
    $path = base_path("tests/Golden/szamlazz/{$name}.xml");
    expect(is_file($path))->toBeTrue("Missing golden snapshot {$path}");

    return rtrim((string) file_get_contents($path), "\n");
}

it('belföldi számla, 27%', function () {
    rescue(fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest()), report: false);

    expect(captured_xml())->toBe(golden_xml('invoice-domestic-27'));
});

it('fordított adózású EU B2B számla', function () {
    // The rate as the billing path states it for reverse charge: the
    // configured provider code (ventpay.invoicing.szamlazz.vat_codes), not 27.
    $huf = new Currency('HUF', 0);

    rescue(fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest([
        'amounts' => new FiscalAmounts(Money::of(10_000, $huf), Money::of(0, $huf), Money::of(10_000, $huf), (string) config('ventpay.invoicing.szamlazz.vat_codes.reverse_charge')),
        'taxReference' => 'Fordított adózás — 2006/112/EK irányelv 196. cikk, Áfa tv. 37. § (1)',
        'outsideHungarianVat' => true,
    ])), report: false);

    expect(captured_xml())->toBe(golden_xml('invoice-reverse-charge'));
});

it('sztornó', function () {
    rescue(fn () => app(Invoicer::class)->storno(new StornoRequest(
        number: '2026-A-1',
        reason: 'Téves kiállítás',
        documentReference: 'credit:c1',
        idempotencyKey: 'storno-1',
    )), report: false);

    expect(captured_xml())->toBe(golden_xml('storno'));
});
