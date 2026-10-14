<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #83 (b1), PR #91 review, mirrored onto the token package
 * trigger: `ventpay_refuse_published_token_package_price_change()` filters
 * its lookup by the writing ROW's own tenant_id (PR #72 review) — which does
 * nothing when the caller's statement sets that tenant_id to the TARGET
 * tenant. See `PlanVersionFreezeTenantSpoofingTest` for the full mechanism:
 * a BEFORE ROW trigger runs before RLS's own WITH CHECK, so a spoofed
 * tenant_id reaches the lookup honestly matching the row it is asking about.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    $this->context->bind($this->alpha->id, Mode::Test);

    $productId = (string) Str::uuid();
    DB::insert(
        "insert into products (id, tenant_id, key, name, token_tax_rate_kind, created_at, updated_at)
         values (?, ?, 'ventsign', 'ventSign', 'standard', now(), now())",
        [$productId, $this->alpha->id]
    );

    // Created as a DRAFT, its price added, THEN published — a price cannot
    // be inserted against an already-published package at all (the freeze
    // trigger refuses that regardless of tenant), so publishing has to
    // happen last, exactly as the real create → price → publish flow does.
    $this->publishedPackageId = (string) Str::uuid();
    DB::insert(
        "insert into token_packages (id, tenant_id, product_id, key, name, token_count, tax_rate_kind, created_at, updated_at)
         values (?, ?, ?, 'signatures-100', '100 signatures', 100, 'standard', now(), now())",
        [$this->publishedPackageId, $this->alpha->id, $productId]
    );
    $this->publishedPricePackageRowId = (string) Str::uuid();
    DB::insert(
        "insert into token_package_prices (id, tenant_id, token_package_id, currency, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'HUF', 50000, now(), now())",
        [$this->publishedPricePackageRowId, $this->alpha->id, $this->publishedPackageId]
    );
    DB::update('update token_packages set published_at = now() where id = ?', [$this->publishedPackageId]);

    $this->draftPackageId = (string) Str::uuid();
    DB::insert(
        "insert into token_packages (id, tenant_id, product_id, key, name, token_count, tax_rate_kind, created_at, updated_at)
         values (?, ?, ?, 'signatures-200', '200 signatures', 200, 'standard', now(), now())",
        [$this->draftPackageId, $this->alpha->id, $productId]
    );

    $this->context->forget();
});

/**
 * @return array{0: string, 1: bool}
 */
function token_price_spoof_probe(callable $statement): array
{
    try {
        DB::transaction($statement);
        test()->fail('the write was expected to fail');
    } catch (QueryException $e) {
        return [(string) $e->getCode(), str_contains($e->getMessage(), 'row-level security policy')];
    }
}

it('BETA munkamenetben, ALPHA tenant_id-vel beszúrt token_package_price mindig 42501 — publikált, draft, nemlétező egyaránt', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $insert = fn (string $packageId) => DB::insert(
        "insert into token_package_prices (id, tenant_id, token_package_id, currency, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'HUF', 100, now(), now())",
        [(string) Str::uuid(), $this->alpha->id, $packageId]
    );

    $published = token_price_spoof_probe(fn () => $insert($this->publishedPackageId));
    $draft = token_price_spoof_probe(fn () => $insert($this->draftPackageId));
    $nonexistent = token_price_spoof_probe(fn () => $insert((string) Str::uuid()));

    expect($published[0])->toBe('42501')
        ->and($draft[0])->toBe('42501')
        ->and($nonexistent[0])->toBe('42501')
        ->and($published)->toBe($draft)
        ->and($published)->toBe($nonexistent);
});

it('BETA a SAJÁT token_package_price sorát ALPHA csomagra és tenant_id-ra próbálva átírni (UPDATE) is 42501-et kap', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $betaProductId = (string) Str::uuid();
    DB::insert(
        "insert into products (id, tenant_id, key, name, token_tax_rate_kind, created_at, updated_at)
         values (?, ?, 'ventsign', 'ventSign', 'standard', now(), now())",
        [$betaProductId, $this->beta->id]
    );
    $betaPackageId = (string) Str::uuid();
    DB::insert(
        "insert into token_packages (id, tenant_id, product_id, key, name, token_count, tax_rate_kind, created_at, updated_at)
         values (?, ?, ?, 'signatures-50', '50 signatures', 50, 'standard', now(), now())",
        [$betaPackageId, $this->beta->id, $betaProductId]
    );
    $betaPriceRowId = (string) Str::uuid();
    DB::insert(
        "insert into token_package_prices (id, tenant_id, token_package_id, currency, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'HUF', 5000, now(), now())",
        [$betaPriceRowId, $this->beta->id, $betaPackageId]
    );

    $update = fn (string $packageId) => DB::update(
        'update token_package_prices set tenant_id = ?, token_package_id = ? where id = ?',
        [$this->alpha->id, $packageId, $betaPriceRowId]
    );

    $published = token_price_spoof_probe(fn () => $update($this->publishedPackageId));
    $draft = token_price_spoof_probe(fn () => $update($this->draftPackageId));
    $nonexistent = token_price_spoof_probe(fn () => $update((string) Str::uuid()));

    expect($published[0])->toBe('42501')
        ->and($draft[0])->toBe('42501')
        ->and($nonexistent[0])->toBe('42501')
        ->and($published)->toBe($draft)
        ->and($published)->toBe($nonexistent);

    $this->context->bind($this->beta->id, Mode::Test);
    expect(DB::table('token_package_prices')->where('id', $betaPriceRowId)->value('token_package_id'))
        ->toBe($betaPackageId);
});
