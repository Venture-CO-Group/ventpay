<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\FileStore;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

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

it('útvonal-kitörést nem enged', function () {
    expect(fn () => app(FileStore::class)->put('../../.env', 'x'))->toThrow(InvalidArgumentException::class);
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
