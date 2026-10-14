<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Infrastructure\PendingVaultArchive;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Contracts\Filesystem\Filesystem;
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
    $this->context->bind($this->tenant->id, Mode::Test);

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
    $this->context->bind($beta->id, Mode::Test);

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

it('a saját hivatkozását törli (M6.6b)', function () {
    $reference = $this->archive->store('fd-torol', new PdfResult('%PDF-1.4 teszt'));

    $this->archive->discard($reference);

    Storage::disk('local')->assertMissing($reference);
});

it('mást nem töröl: idegen bérlő, kilépő útvonal, nem PDF, abszolút út', function (string $reference) {
    Storage::disk('local')->put('ventvault-pending/masik-berlo/fd.pdf', 'x');
    Storage::disk('local')->put('titok.txt', 'x');

    expect(fn () => $this->archive->discard(str_replace('{tenant}', $this->tenant->id, $reference)))
        ->toThrow(InvalidArgumentException::class);

    Storage::disk('local')->assertExists('ventvault-pending/masik-berlo/fd.pdf');
    Storage::disk('local')->assertExists('titok.txt');
})->with([
    'idegen bérlő' => ['ventvault-pending/masik-berlo/fd.pdf'],
    'kilépő útvonal' => ['ventvault-pending/{tenant}/../../titok.txt.pdf'],
    'nem PDF' => ['ventvault-pending/{tenant}/fd.txt'],
    'abszolút út' => ['/etc/passwd.pdf'],
]);

it('visszaolvassa, amit eltárolt — bitre ugyanazt', function () {
    $reference = $this->archive->store('fd-olvas', new PdfResult('%PDF-1.4 tartalom'));

    $pdf = $this->archive->retrieve($reference);

    expect($pdf->bytes)->toBe('%PDF-1.4 tartalom')
        ->and($pdf->contentType)->toBe('application/pdf');
});

it('mást nem olvas: idegen bérlő, kilépő útvonal, nem PDF, abszolút út', function (string $reference) {
    Storage::disk('local')->put('ventvault-pending/masik-berlo/fd.pdf', 'x');
    Storage::disk('local')->put('titok.txt', 'x');

    expect(fn () => $this->archive->retrieve(str_replace('{tenant}', $this->tenant->id, $reference)))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'idegen bérlő' => ['ventvault-pending/masik-berlo/fd.pdf'],
    'kilépő útvonal' => ['ventvault-pending/{tenant}/../../titok.txt.pdf'],
    'nem PDF' => ['ventvault-pending/{tenant}/fd.txt'],
    'abszolút út' => ['/etc/passwd.pdf'],
]);

it('saját alakú, de nem létező hivatkozásra hibázik — nem üres dokumentumot ad', function () {
    $reference = 'ventvault-pending/'.$this->tenant->id.'/nincs-ilyen.pdf';

    expect(fn () => $this->archive->retrieve($reference))->toThrow(RuntimeException::class);
});

it('a törölt hivatkozást a retrieve() után sem olvassa vissza', function () {
    $reference = $this->archive->store('fd-torolve', new PdfResult('%PDF-1.4'));

    $this->archive->discard($reference);

    expect(fn () => $this->archive->retrieve($reference))->toThrow(RuntimeException::class);
});

it('szimbolikus linket nem olvas vissza — a cél bárhová mutathatna', function () {
    // A saját prefixe alatt egy szimbolikus link ugyanúgy megfelelne az
    // `assertOwnReference()` sztring-alakú ellenőrzésének, mint egy valódi
    // fájl — a cél viszont bárhol lehet, amit a folyamat olvashat.
    Storage::disk('local')->put('ventvault-pending/'.$this->tenant->id.'/dummy.pdf', 'x');

    $secret = sys_get_temp_dir().'/ventpay-titok-'.uniqid('', true).'.pdf';
    file_put_contents($secret, '%PDF-1.4 titok');

    $reference = 'ventvault-pending/'.$this->tenant->id.'/link.pdf';
    symlink($secret, Storage::disk('local')->path($reference));

    try {
        expect(fn () => $this->archive->retrieve($reference))->toThrow(InvalidArgumentException::class);
    } finally {
        unlink($secret);
    }
});

it('szimbolikus linket nem töröl — a cél bárhová mutathatna', function () {
    Storage::disk('local')->put('ventvault-pending/'.$this->tenant->id.'/dummy2.pdf', 'x');

    $secret = sys_get_temp_dir().'/ventpay-titok-'.uniqid('', true).'.pdf';
    file_put_contents($secret, 'x');

    $reference = 'ventvault-pending/'.$this->tenant->id.'/link2.pdf';
    symlink($secret, Storage::disk('local')->path($reference));

    try {
        expect(fn () => $this->archive->discard($reference))->toThrow(InvalidArgumentException::class);
        // A cél érintetlen maradt — sem a link nem törölte, sem azon
        // keresztül a mögötte lévő fájlt.
        expect(file_exists($secret))->toBeTrue();
    } finally {
        unlink($secret);
    }
});

it('ha a fájl a törlés után is ott van, hibát dob — nem jelenti töröltnek', function () {
    $reference = 'ventvault-pending/'.$this->tenant->id.'/fd-ragad.pdf';

    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('delete')->with($reference)->andReturn(false);
    $disk->shouldReceive('exists')->with($reference)->andReturn(true);
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);

    $archive = new PendingVaultArchive(app('filesystem'), $this->context);

    expect(fn () => $archive->discard($reference))->toThrow(RuntimeException::class, 'could not be removed');
});
