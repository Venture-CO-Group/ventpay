<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 13.4: a PDF a ventVaultba megy, ha engedélyezett — különben
 * lokális diskre, `TODO: ventVault` jelöléssel.
 *
 * A „egy képesség — egy gazda" szabály: ventPay nem épít saját titkosított
 * fájltárolót. Amíg a gazda nem él, a fájl ott van, de a rendszer TUDJA, hogy
 * ideiglenes helyen van, és ezt ki is mondja.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->archive = app(DocumentArchive::class);
});

it('ventVault nélkül lokálisan tárol, MEGJELÖLT könyvtárban', function () {
    config()->set('ventpay.family.ventvault_enabled', false);

    $reference = $this->archive->store('fd-1', new PdfResult('%PDF-1.4 teszt'));

    // A könyvtár neve maga a TODO: aki ránéz a kötetre, látja, hogy ez nem a
    // végleges hely, és hogy titkosítatlan.
    expect($reference)->toStartWith('ventvault-pending/')
        ->and($reference)->toContain($this->tenant->id);

    Storage::disk('local')->assertExists($reference);
});

it('és megmondja, hogy ez ideiglenes — nem csendben teszi le', function () {
    config()->set('ventpay.family.ventvault_enabled', false);

    Log::spy();

    $this->archive->store('fd-2', new PdfResult('%PDF-1.4'));

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message): bool => str_contains($message, 'ventVault')
    );
});

it('a bérlők fájljai NEM keverednek', function () {
    config()->set('ventpay.family.ventvault_enabled', false);

    $first = $this->archive->store('fd-3', new PdfResult('%PDF-A'));

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);
    $this->context->bind($beta->id);

    $second = app(DocumentArchive::class)->store('fd-3', new PdfResult('%PDF-B'));

    // Ugyanaz a dokumentum-azonosító, két bérlő, két külön útvonal — különben
    // az egyik felülírná a másik számláját.
    expect($first)->not->toBe($second);

    expect(Storage::disk('local')->get($first))->toBe('%PDF-A')
        ->and(Storage::disk('local')->get($second))->toBe('%PDF-B');
});

it('bérlő kötés nélkül nem tárol', function () {
    config()->set('ventpay.family.ventvault_enabled', false);
    $this->context->forget();

    expect(fn () => $this->archive->store('fd-4', new PdfResult('%PDF')))
        ->toThrow(TenantContextMissing::class);
});

it('üres PDF-et nem archivál', function () {
    // Egy nulla bájtos „számla" a szolgáltató hibája, nem egy dokumentum — és
    // eltárolva úgy nézne ki, mintha meglenne.
    config()->set('ventpay.family.ventvault_enabled', false);

    expect(fn () => $this->archive->store('fd-5', new PdfResult('')))
        ->toThrow(InvalidArgumentException::class);
});

it('ami nem PDF, azt sem', function () {
    // A szolgáltató hibaoldalt is küldhet 200-zal. Eltárolva nyolc évig egy
    // HTML-t őriznénk számla néven.
    config()->set('ventpay.family.ventvault_enabled', false);

    expect(fn () => $this->archive->store('fd-6', new PdfResult('<html>hiba</html>')))
        ->toThrow(InvalidArgumentException::class);
});

it('ventVault engedélyezve NEM ír lokálisra — hanem megáll, amíg nincs bekötve', function () {
    // A gazda még nem él. A kapcsoló felkapcsolva viszont azt ígéri, hogy a
    // fájl titkosítva, a ventVaultban van — és ezt csendben lokális diskre
    // írva hazugság lenne.
    config()->set('ventpay.family.ventvault_enabled', true);

    expect(fn () => $this->archive->store('fd-7', new PdfResult('%PDF-1.4')))
        ->toThrow(RuntimeException::class, 'ventVault');

    expect(Storage::disk('local')->allFiles())->toBe([]);
});
