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
 * HUMAN-QUEUE #83: `ventpay_refuse_published_child_change()` is SECURITY
 * DEFINER and used to look prices and plan_versions up by id alone. A raw
 * application-role write naming another tenant's UUID could tell a published
 * row from a draft — or from one that does not exist at all — purely from
 * the error code that came back (check_violation from the trigger's own
 * "published" refusal vs. foreign_key_violation once the row level security
 * bypass ran out). Mirrors the fix the token package trigger already carries
 * (PR #72 review): every lookup inside the function also filters on the
 * writing row's own tenant_id.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    $this->context->bind($this->alpha->id, Mode::Test);

    $planId = (string) Str::uuid();
    DB::insert(
        "insert into products (id, tenant_id, key, name, created_at, updated_at) values (?, ?, 'ventstudio', 'ventStudio', now(), now())",
        [$productId = (string) Str::uuid(), $this->alpha->id]
    );
    DB::insert(
        "insert into plans (id, tenant_id, product_id, key, name, created_at, updated_at) values (?, ?, ?, 'pro', 'Pro', now(), now())",
        [$planId, $this->alpha->id, $productId]
    );
    DB::insert(
        'insert into plan_versions (id, tenant_id, plan_id, version, created_at, updated_at) values (?, ?, ?, 1, now(), now())',
        [$this->publishedVersionId = (string) Str::uuid(), $this->alpha->id, $planId]
    );
    DB::insert(
        "insert into prices (id, tenant_id, plan_version_id, currency, billing_interval, model, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'HUF', 'month', 'flat', 11900, now(), now())",
        [$this->publishedPriceId = (string) Str::uuid(), $this->alpha->id, $this->publishedVersionId]
    );
    DB::update('update plan_versions set published_at = now() where id = ?', [$this->publishedVersionId]);

    $this->context->forget();
});

it('idegen bérlő PUBLIKÁLT verziójára írás ugyanazt a hibát adja, mint egy nemlétező azonosító', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    // EUR, not the alpha fixture's HUF: with the same currency and interval
    // this would collide with the fixture price on the unique index before
    // the FK check the test is isolating even ran.
    $probe = fn (string $planVersionId) => DB::insert(
        "insert into prices (id, tenant_id, plan_version_id, currency, billing_interval, model, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'EUR', 'month', 'flat', 500, now(), now())",
        [(string) Str::uuid(), $this->beta->id, $planVersionId]
    );

    // Each probe runs inside its own savepoint (DB::transaction nests one,
    // since the test itself is already inside RefreshDatabase's outer
    // transaction): Postgres aborts the whole transaction on the first
    // error, and a bare try/catch here would poison the second probe.
    $codeFor = function (string $planVersionId) use ($probe): string {
        try {
            DB::transaction(fn () => $probe($planVersionId));
            $this->fail('the insert was expected to fail');
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    };

    $crossTenantCode = $codeFor($this->publishedVersionId);
    $nonexistentCode = $codeFor((string) Str::uuid());

    // Both must be the foreign key violation the constraint itself raises —
    // never the trigger's own check_violation, which would mean the trigger
    // saw (and answered about) a row belonging to another tenant.
    expect($crossTenantCode)->toBe('23503')
        ->and($nonexistentCode)->toBe('23503')
        ->and($crossTenantCode)->toBe($nonexistentCode);
});

it('idegen bérlő árára fűzött ártétel ugyanazt a hibát adja, mint egy nemlétező ár', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $probe = fn (string $priceId) => DB::insert(
        'insert into price_tiers (id, tenant_id, price_id, tier_order, unit_amount_minor, flat_amount_minor, created_at, updated_at)
         values (?, ?, ?, 1, 100, 0, now(), now())',
        [(string) Str::uuid(), $this->beta->id, $priceId]
    );

    // Both the SQLSTATE and the message have to match: check_violation is the
    // code for BOTH "not visible" and "is published and cannot be changed",
    // so a code-only comparison would miss the oracle the message itself is.
    $outcomeFor = function (string $priceId) use ($probe): array {
        try {
            DB::transaction(fn () => $probe($priceId));
            $this->fail('the insert was expected to fail');
        } catch (QueryException $e) {
            return [(string) $e->getCode(), str_contains($e->getMessage(), 'not visible')];
        }
    };

    $crossTenant = $outcomeFor($this->publishedPriceId);
    $nonexistent = $outcomeFor((string) Str::uuid());

    // The trigger's own "not visible" check_violation — a tier naming another
    // tenant's price is refused before it can even ask whether that price's
    // version is published, exactly as it is for a price that never existed.
    expect($crossTenant)->toBe(['23514', true])
        ->and($nonexistent)->toBe(['23514', true])
        ->and($crossTenant)->toBe($nonexistent);
});

it('a saját bérlőn belül a publikált verzió védelme él marad', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    try {
        DB::insert(
            "insert into prices (id, tenant_id, plan_version_id, currency, billing_interval, model, amount_minor, created_at, updated_at)
             values (?, ?, ?, 'EUR', 'month', 'flat', 500, now(), now())",
            [(string) Str::uuid(), $this->alpha->id, $this->publishedVersionId]
        );
        $this->fail('the insert was expected to fail');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');
        expect($e->getMessage())->toContain('is published and its rows cannot be changed');
    }
});
