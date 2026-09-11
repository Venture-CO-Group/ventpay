<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\FileStore;
use App\Modules\Platform\Infrastructure\Storage\NullFileStore;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    Storage::fake('local');
});

it('lokális diskre ír, TODO: ventVault jelöléssel', function () {
    Log::spy();

    // A logger a fake után kerül a store-ba — fordítva a spy már nem cserélne
    // le semmit.
    $stored = app(FileStore::class)->put('invoices/NULL-INV-0001.pdf', '%PDF-1.4 fixture');

    Storage::disk('local')->assertExists($stored->path);

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message): bool => str_starts_with($message, 'TODO: ventVault'));
});

it('a visszaolvasás bitre ugyanazt adja', function () {
    $bytes = random_bytes(256);

    $files = app(FileStore::class);
    $stored = $files->put('archive/blob.bin', $bytes);

    expect($files->get($stored->path))->toBe($bytes)
        ->and($stored->size)->toBe(256);
});

it('a ventVaultra váró fájl külön prefixen ül', function () {
    // Amikor a ventVault él, ez a könyvtár a migrálandó állomány listája.
    // Ha bele van keverve minden másba, a migráció találgatás lesz.
    $stored = app(FileStore::class)->put('invoices/a.pdf', 'x');

    expect($stored->path)->toStartWith('ventvault-pending/');
});

it('útvonal-kitörést nem enged', function (string $path) {
    expect(fn () => app(FileStore::class)->put($path, 'x'))->toThrow(InvalidArgumentException::class);
})->with([
    'szülő elöl' => '../../.env',
    'szülő középen' => 'invoices/../../secrets.env',
    'szülő a prefix után' => 'ventvault-pending/../escape.pdf',
    'pont szegmens' => 'invoices/./a.pdf',
    'üres szegmens' => 'invoices//a.pdf',
    'nullbájt' => "invoices/a\0.pdf",
    'üres' => '',
    'csak perjel' => '/',
]);

it('a pont a fájlnévben nem kitörés', function () {
    // A `str_contains($path, '..')` egy `2026..2027.pdf` nevű fájlt is
    // elutasítana, és megállítana egy archiválási futást.
    expect(app(FileStore::class)->put('reports/2026..2027.pdf', 'x')->path)
        ->toBe('ventvault-pending/reports/2026..2027.pdf');
});

it('a meglévő fájlt nem írja felül némán', function () {
    $files = app(FileStore::class);
    $files->put('invoices/c.pdf', 'első');

    expect(fn () => $files->put('invoices/c.pdf', 'második'))->toThrow(RuntimeException::class)
        ->and($files->get('invoices/c.pdf'))->toBe('első');

    // Felülírni lehet, de csak kimondva.
    $files->put('invoices/c.pdf', 'második', overwrite: true);

    expect($files->get('invoices/c.pdf'))->toBe('második');
});

it('nem létező fájlra hibázik, nem üres sztringet ad', function () {
    expect(fn () => app(FileStore::class)->get('ventvault-pending/nincs.pdf'))
        ->toThrow(RuntimeException::class);
});

it('a törlés után tényleg nincs ott', function () {
    $files = app(FileStore::class);
    $stored = $files->put('invoices/b.pdf', 'x');

    $files->delete($stored->path);

    Storage::disk('local')->assertMissing($stored->path);
});

it('az írási hibát nem jelenti sikernek', function () {
    // A lokális disk `throw => false` módban van: telítettség, csak olvasható
    // kötet vagy hiányzó jog esetén `false` jön vissza, nem kivétel. Aki ezt
    // eldobja, nyolc évig őrzendő számlát jelent archiváltnak nulla kiírt
    // bájttal.
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('exists')->andReturnFalse();
    $disk->shouldReceive('put')->andReturnFalse();

    $factory = Mockery::mock(FilesystemFactory::class);
    $factory->shouldReceive('disk')->andReturn($disk);

    $store = new NullFileStore($factory, app(LoggerInterface::class));

    expect(fn () => $store->put('invoices/d.pdf', 'x'))->toThrow(RuntimeException::class);
});

it('az olvasási hibát sem — üres dokumentumot nem ad vissza', function () {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('exists')->andReturnTrue();
    // exists() csak a „nincs ott"-at zárja ki; jogosultság-változás vagy I/O
    // hiba esetén a get() null-t ad, és a `(string) null` üres számlát adna.
    $disk->shouldReceive('get')->andReturnNull();

    $factory = Mockery::mock(FilesystemFactory::class);
    $factory->shouldReceive('disk')->andReturn($disk);

    $store = new NullFileStore($factory, app(LoggerInterface::class));

    expect(fn () => $store->get('invoices/d.pdf'))->toThrow(RuntimeException::class);
});

it('a sikertelen törlést sem nyeli le', function () {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('delete')->andReturnFalse();

    $factory = Mockery::mock(FilesystemFactory::class);
    $factory->shouldReceive('disk')->andReturn($disk);

    $store = new NullFileStore($factory, app(LoggerInterface::class));

    expect(fn () => $store->delete('invoices/d.pdf'))->toThrow(RuntimeException::class);
});

it('a backslash és a tilde sem storable útvonal', function (string $path) {
    expect(fn () => app(FileStore::class)->put($path, 'x'))->toThrow(InvalidArgumentException::class);
})->with(['backslash' => 'invoices\\..\\x.pdf', 'tilde' => '~/.ssh/id_rsa']);
