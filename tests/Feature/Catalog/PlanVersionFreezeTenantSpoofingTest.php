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
 * HUMAN-QUEUE #83 (b1, PR #91 review): the tenant-scoped lookups
 * `PlanVersionFreezeTenancyTest` covers are not the whole oracle.
 *
 * A BEFORE ROW trigger runs before RLS's own `WITH CHECK` — so a session
 * bound to beta that writes a row whose OWN `tenant_id` column claims alpha
 * reaches the trigger's lookups with a tenant_id that genuinely matches
 * alpha's real rows. The first fix's filter (the row's own tenant_id) has
 * nothing to catch: the row's tenant_id IS alpha, honestly. What answers
 * "published or not" is not the session, it is whatever the INSERT/UPDATE
 * statement itself claims — and RLS has not been consulted yet.
 *
 * The fix: before any lookup, compare the row's own tenant_id against the
 * SESSION's tenant (`ventpay.tenant_id`). A mismatch — for a non-owner
 * caller — returns immediately, no lookup, no exception. The row then falls
 * through to RLS's `WITH CHECK`, which every scoped table already carries,
 * and that refuses with the same 42501 an ordinary cross-tenant write gets.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    $this->context->bind($this->alpha->id, Mode::Test);

    $productId = (string) Str::uuid();
    DB::insert(
        "insert into products (id, tenant_id, key, name, created_at, updated_at) values (?, ?, 'ventstudio', 'ventStudio', now(), now())",
        [$productId, $this->alpha->id]
    );
    $planId = (string) Str::uuid();
    DB::insert(
        "insert into plans (id, tenant_id, product_id, key, name, created_at, updated_at) values (?, ?, ?, 'pro', 'Pro', now(), now())",
        [$planId, $this->alpha->id, $productId]
    );

    $this->featureId = (string) Str::uuid();
    DB::insert(
        "insert into features (id, tenant_id, key, name, created_at, updated_at) values (?, ?, 'seats', 'Seats', now(), now())",
        [$this->featureId, $this->alpha->id]
    );

    // A PUBLISHED version, with a price and a feature limit hanging off it.
    $this->publishedVersionId = (string) Str::uuid();
    DB::insert(
        'insert into plan_versions (id, tenant_id, plan_id, version, created_at, updated_at) values (?, ?, ?, 1, now(), now())',
        [$this->publishedVersionId, $this->alpha->id, $planId]
    );
    $this->publishedPriceId = (string) Str::uuid();
    DB::insert(
        "insert into prices (id, tenant_id, plan_version_id, currency, billing_interval, model, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'HUF', 'month', 'flat', 11900, now(), now())",
        [$this->publishedPriceId, $this->alpha->id, $this->publishedVersionId]
    );
    DB::update('update plan_versions set published_at = now() where id = ?', [$this->publishedVersionId]);

    // A DRAFT version, unpublished, with its own price — so a "draft"
    // outcome is measured against a real row, not only a nonexistent one.
    $this->draftVersionId = (string) Str::uuid();
    DB::insert(
        'insert into plan_versions (id, tenant_id, plan_id, version, created_at, updated_at) values (?, ?, ?, 2, now(), now())',
        [$this->draftVersionId, $this->alpha->id, $planId]
    );
    $this->draftPriceId = (string) Str::uuid();
    DB::insert(
        "insert into prices (id, tenant_id, plan_version_id, currency, billing_interval, model, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'HUF', 'month', 'flat', 5000, now(), now())",
        [$this->draftPriceId, $this->alpha->id, $this->draftVersionId]
    );

    $this->context->forget();
});

/**
 * Each probe in its own savepoint: Postgres aborts the whole transaction on
 * the first error, and a bare try/catch would poison every probe after it.
 *
 * The message itself is never compared for equality across probes: Laravel's
 * `QueryException::getMessage()` embeds the statement's own bound values
 * (a different plan_version_id/price_id per probe, by design), so two
 * genuinely identical REFUSALS would still produce two different strings.
 * What is compared is the SQLSTATE and whether RLS's own wording is present
 * — that is the fact this test is about.
 *
 * @return array{0: string, 1: bool}
 */
function spoof_probe(callable $statement): array
{
    try {
        DB::transaction($statement);
        test()->fail('the write was expected to fail');
    } catch (QueryException $e) {
        return [(string) $e->getCode(), str_contains($e->getMessage(), 'row-level security policy')];
    }
}

it('BETA munkamenetben, ALPHA tenant_id-vel beszúrt price/plan_feature sor mindig 42501 — publikált, draft, nemlétező egyaránt', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $cases = [
        'prices' => fn (string $versionId) => DB::insert(
            "insert into prices (id, tenant_id, plan_version_id, currency, billing_interval, model, amount_minor, created_at, updated_at)
             values (?, ?, ?, 'HUF', 'month', 'flat', 777, now(), now())",
            [(string) Str::uuid(), $this->alpha->id, $versionId]
        ),
        'plan_features' => fn (string $versionId) => DB::insert(
            'insert into plan_features (id, tenant_id, plan_version_id, feature_id, limit_value, created_at, updated_at)
             values (?, ?, ?, ?, 5, now(), now())',
            [(string) Str::uuid(), $this->alpha->id, $versionId, $this->featureId]
        ),
    ];

    foreach ($cases as $table => $insert) {
        $published = spoof_probe(fn () => $insert($this->publishedVersionId));
        $draft = spoof_probe(fn () => $insert($this->draftVersionId));
        $nonexistent = spoof_probe(fn () => $insert((string) Str::uuid()));

        // 42501: RLS's own `WITH CHECK` refusal. Never the trigger's
        // check_violation — that would mean the trigger looked alpha's row
        // up and answered about it before RLS ever ran.
        expect($published[0])->toBe('42501', "{$table}: published version");
        expect($draft[0])->toBe('42501', "{$table}: draft version");
        expect($nonexistent[0])->toBe('42501', "{$table}: nonexistent version");
        expect($published)->toBe($draft, "{$table}: published vs. draft outcome differs");
        expect($published)->toBe($nonexistent, "{$table}: published vs. nonexistent outcome differs");
    }
});

it('BETA munkamenetben, ALPHA tenant_id-vel beszúrt price_tier is mindig 42501', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $insert = fn (string $priceId) => DB::insert(
        'insert into price_tiers (id, tenant_id, price_id, tier_order, unit_amount_minor, flat_amount_minor, created_at, updated_at)
         values (?, ?, ?, 1, 100, 0, now(), now())',
        [(string) Str::uuid(), $this->alpha->id, $priceId]
    );

    $published = spoof_probe(fn () => $insert($this->publishedPriceId));
    $draft = spoof_probe(fn () => $insert($this->draftPriceId));
    $nonexistent = spoof_probe(fn () => $insert((string) Str::uuid()));

    expect($published[0])->toBe('42501')
        ->and($draft[0])->toBe('42501')
        ->and($nonexistent[0])->toBe('42501')
        ->and($published)->toBe($draft)
        ->and($published)->toBe($nonexistent);
});

it('BETA a SAJÁT price sorát ALPHA verzióra és tenant_id-ra próbálva átírni (UPDATE) is 42501-et kap', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $betaProductId = (string) Str::uuid();
    DB::insert(
        "insert into products (id, tenant_id, key, name, created_at, updated_at) values (?, ?, 'ventstudio', 'ventStudio', now(), now())",
        [$betaProductId, $this->beta->id]
    );
    $betaPlanId = (string) Str::uuid();
    DB::insert(
        "insert into plans (id, tenant_id, product_id, key, name, created_at, updated_at) values (?, ?, ?, 'pro', 'Pro', now(), now())",
        [$betaPlanId, $this->beta->id, $betaProductId]
    );
    $betaVersionId = (string) Str::uuid();
    DB::insert(
        'insert into plan_versions (id, tenant_id, plan_id, version, created_at, updated_at) values (?, ?, ?, 1, now(), now())',
        [$betaVersionId, $this->beta->id, $betaPlanId]
    );
    $betaPriceId = (string) Str::uuid();
    DB::insert(
        "insert into prices (id, tenant_id, plan_version_id, currency, billing_interval, model, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'HUF', 'month', 'flat', 1000, now(), now())",
        [$betaPriceId, $this->beta->id, $betaVersionId]
    );

    // The row stays beta's after each failed probe (rolled back to the
    // savepoint), so the same row is reused across all three attempts.
    $update = fn (string $versionId) => DB::update(
        'update prices set tenant_id = ?, plan_version_id = ? where id = ?',
        [$this->alpha->id, $versionId, $betaPriceId]
    );

    $published = spoof_probe(fn () => $update($this->publishedVersionId));
    $draft = spoof_probe(fn () => $update($this->draftVersionId));
    $nonexistent = spoof_probe(fn () => $update((string) Str::uuid()));

    expect($published[0])->toBe('42501')
        ->and($draft[0])->toBe('42501')
        ->and($nonexistent[0])->toBe('42501')
        ->and($published)->toBe($draft)
        ->and($published)->toBe($nonexistent);

    // And the row genuinely never moved — still beta's, still pointed at
    // its own version, after every rejected attempt.
    $this->context->bind($this->beta->id, Mode::Test);
    expect(DB::table('prices')->where('id', $betaPriceId)->value('plan_version_id'))->toBe($betaVersionId);
});

it('BETA a SAJÁT price_tier sorát ALPHA árra és tenant_id-ra próbálva átírni (UPDATE) is 42501-et kap', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $betaProductId = (string) Str::uuid();
    DB::insert(
        "insert into products (id, tenant_id, key, name, created_at, updated_at) values (?, ?, 'ventstudio', 'ventStudio', now(), now())",
        [$betaProductId, $this->beta->id]
    );
    $betaPlanId = (string) Str::uuid();
    DB::insert(
        "insert into plans (id, tenant_id, product_id, key, name, created_at, updated_at) values (?, ?, ?, 'pro', 'Pro', now(), now())",
        [$betaPlanId, $this->beta->id, $betaProductId]
    );
    $betaVersionId = (string) Str::uuid();
    DB::insert(
        'insert into plan_versions (id, tenant_id, plan_id, version, created_at, updated_at) values (?, ?, ?, 1, now(), now())',
        [$betaVersionId, $this->beta->id, $betaPlanId]
    );
    $betaPriceId = (string) Str::uuid();
    DB::insert(
        "insert into prices (id, tenant_id, plan_version_id, currency, billing_interval, model, amount_minor, created_at, updated_at)
         values (?, ?, ?, 'HUF', 'month', 'flat', 1000, now(), now())",
        [$betaPriceId, $this->beta->id, $betaVersionId]
    );
    $betaTierId = (string) Str::uuid();
    DB::insert(
        'insert into price_tiers (id, tenant_id, price_id, tier_order, unit_amount_minor, flat_amount_minor, created_at, updated_at)
         values (?, ?, ?, 1, 50, 0, now(), now())',
        [$betaTierId, $this->beta->id, $betaPriceId]
    );

    $update = fn (string $priceId) => DB::update(
        'update price_tiers set tenant_id = ?, price_id = ? where id = ?',
        [$this->alpha->id, $priceId, $betaTierId]
    );

    $published = spoof_probe(fn () => $update($this->publishedPriceId));
    $draft = spoof_probe(fn () => $update($this->draftPriceId));
    $nonexistent = spoof_probe(fn () => $update((string) Str::uuid()));

    expect($published[0])->toBe('42501')
        ->and($draft[0])->toBe('42501')
        ->and($nonexistent[0])->toBe('42501')
        ->and($published)->toBe($draft)
        ->and($published)->toBe($nonexistent);
});

it('BETA a SAJÁT plan_feature sorát ALPHA verzióra és tenant_id-ra próbálva átírni (UPDATE) is 42501-et kap', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $betaProductId = (string) Str::uuid();
    DB::insert(
        "insert into products (id, tenant_id, key, name, created_at, updated_at) values (?, ?, 'ventstudio', 'ventStudio', now(), now())",
        [$betaProductId, $this->beta->id]
    );
    $betaPlanId = (string) Str::uuid();
    DB::insert(
        "insert into plans (id, tenant_id, product_id, key, name, created_at, updated_at) values (?, ?, ?, 'pro', 'Pro', now(), now())",
        [$betaPlanId, $this->beta->id, $betaProductId]
    );
    $betaVersionId = (string) Str::uuid();
    DB::insert(
        'insert into plan_versions (id, tenant_id, plan_id, version, created_at, updated_at) values (?, ?, ?, 1, now(), now())',
        [$betaVersionId, $this->beta->id, $betaPlanId]
    );
    $betaFeatureId = (string) Str::uuid();
    DB::insert(
        "insert into features (id, tenant_id, key, name, created_at, updated_at) values (?, ?, 'seats', 'Seats', now(), now())",
        [$betaFeatureId, $this->beta->id]
    );
    $betaFeatureRowId = (string) Str::uuid();
    DB::insert(
        'insert into plan_features (id, tenant_id, plan_version_id, feature_id, limit_value, created_at, updated_at)
         values (?, ?, ?, ?, 3, now(), now())',
        [$betaFeatureRowId, $this->beta->id, $betaVersionId, $betaFeatureId]
    );

    $update = fn (string $versionId) => DB::update(
        'update plan_features set tenant_id = ?, plan_version_id = ? where id = ?',
        [$this->alpha->id, $versionId, $betaFeatureRowId]
    );

    $published = spoof_probe(fn () => $update($this->publishedVersionId));
    $draft = spoof_probe(fn () => $update($this->draftVersionId));
    $nonexistent = spoof_probe(fn () => $update((string) Str::uuid()));

    expect($published[0])->toBe('42501')
        ->and($draft[0])->toBe('42501')
        ->and($nonexistent[0])->toBe('42501')
        ->and($published)->toBe($draft)
        ->and($published)->toBe($nonexistent);
});
