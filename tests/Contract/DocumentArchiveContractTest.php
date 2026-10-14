<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Infrastructure\DocumentArchiveFactory;
use App\Modules\Invoicing\Infrastructure\PendingVaultArchive;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\Drivers\LiveDriverDisabled;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedDocumentArchive;

uses(RefreshesSchema::class);

/**
 * `DocumentArchive` is Invoicing's own "one capability, one owner" contract
 * (specifikáció 13.4): ventVault owns encrypted, retained file storage, and
 * this module must never build a second one. What is tested here is the
 * shape that promise has to hold regardless of which driver answers it —
 * tenant-scoped references, no cross-tenant reads — and the factory that
 * decides which driver that is (`docs/ventpay-fejlesztesi-terv.md` M6.6e).
 */
beforeEach(function () {
    Storage::fake('local');

    $this->context = app(TenantContext::class);
    $this->tenantA = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->tenantB = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);
});

it('a hivatkozás alakja bérlőhöz kötött', function () {
    $this->context->bind($this->tenantA->id, Mode::Test);
    $reference = app(DocumentArchive::class)->store('fd-1', new PdfResult('%PDF-1.4'));

    expect($reference)->toContain($this->tenantA->id)
        ->not->toContain($this->tenantB->id);
});

it('egy másik bérlő hivatkozását retrieve() nem olvassa vissza', function () {
    $this->context->bind($this->tenantA->id, Mode::Test);
    $reference = app(DocumentArchive::class)->store('fd-2', new PdfResult('%PDF-1.4'));

    $this->context->bind($this->tenantB->id, Mode::Test);

    expect(fn () => app(DocumentArchive::class)->retrieve($reference))
        ->toThrow(InvalidArgumentException::class);
});

it('discard() ugyanígy bérlőhöz kötött — más bérlő hivatkozását nem törli', function () {
    $this->context->bind($this->tenantA->id, Mode::Test);
    $reference = app(DocumentArchive::class)->store('fd-3', new PdfResult('%PDF-1.4'));

    $this->context->bind($this->tenantB->id, Mode::Test);

    expect(fn () => app(DocumentArchive::class)->discard($reference))
        ->toThrow(InvalidArgumentException::class);

    // Az eredeti bérlő alatt a fájl érintetlen maradt.
    $this->context->bind($this->tenantA->id, Mode::Test);
    expect(app(DocumentArchive::class)->retrieve($reference)->bytes)->toBe('%PDF-1.4');
});

it('store() és discard() ugyanarra a hivatkozásra egy kört zár le a saját bérlőn', function () {
    $this->context->bind($this->tenantA->id, Mode::Test);
    $archive = app(DocumentArchive::class);

    $reference = $archive->store('fd-4', new PdfResult('%PDF-1.4'));
    $archive->discard($reference);

    expect(fn () => $archive->retrieve($reference))->toThrow(RuntimeException::class);
});

it('store() idempotens: ugyanaz az id ugyanazt a hivatkozást adja, második objektumot nem hoz létre', function () {
    // A `PendingVaultArchive`-nál ez a determinisztikus útvonalból
    // következik: a második hívás ugyanazt a fájlt írja felül, nem egy
    // másodikat hoz létre.
    $this->context->bind($this->tenantA->id, Mode::Test);
    $archive = app(DocumentArchive::class);

    $first = $archive->store('fd-idem', new PdfResult('%PDF-1.4 első'));
    $second = $archive->store('fd-idem', new PdfResult('%PDF-1.4 második'));

    expect($first)->toBe($second)
        ->and(Storage::disk('local')->allFiles('ventvault-pending/'.$this->tenantA->id))->toHaveCount(1);
});

it('S1: a `DocumentArchive::store()` idempotenciáját a dublő is betartja', function () {
    // A `ventpay:archive-pending-to-vault` tesztjei egy `ScriptedDocumentArchive`
    // ellen futnak, mert a valódi `'ventvault'` driver mindig elutasít — ez a
    // teszt azt bizonyítja, hogy a dublő maga is a kontraktust tartja be, nem
    // egy attól eltérő, engedékenyebb viselkedést.
    $archive = new ScriptedDocumentArchive;

    $first = $archive->store('fd-dupla', new PdfResult('%PDF-1.4'));
    $second = $archive->store('fd-dupla', new PdfResult('%PDF-1.4'));

    expect($first)->toBe($second)
        ->and($archive->stored)->toHaveCount(1)
        ->and($archive->storeCalls)->toBe(2);
});

it('a factory alapból a pending archívumot adja', function () {
    expect(app(DocumentArchiveFactory::class)->make())->toBeInstanceOf(PendingVaultArchive::class);
});

it('a factory kapcsoló nélkül elutasítja a ventvault drivert', function () {
    config()->set('ventpay.family.ventvault_enabled', false);

    expect(fn () => app(DocumentArchiveFactory::class)->make('ventvault'))
        ->toThrow(LiveDriverDisabled::class);
});

it('a factory kapcsolóval SEM talál ki élő ventVault klienst — az API még nem létezik', function () {
    // A tulajdonosi döntéshez (a kapcsoló) sem elég: a ventVault `/v1`
    // API-jának ma nulla route-ja van (docs/roadmap.md F4b), tehát a
    // kapcsoló felkapcsolva sem szabad úgy tennie, mintha lenne mit hívni.
    config()->set('ventpay.family.ventvault_enabled', true);

    expect(fn () => app(DocumentArchiveFactory::class)->make('ventvault'))
        ->toThrow(RuntimeException::class, 'ventVault');
});

it('ismeretlen driver névre is elutasít, nem hallgat', function () {
    expect(fn () => app(DocumentArchiveFactory::class)->make('dropbox'))
        ->toThrow(RuntimeException::class);
});
