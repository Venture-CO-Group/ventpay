<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkOrigin;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Application\ProvisionWorkspaceMember;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOrigin;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, CreatesBillingDocuments::class);

/**
 * M6.6c — a bérlő megszűnése (HUMAN-QUEUE #14, #48, #50). A bérlő törlése
 * kaszkáddal vitte volna a számviteli nyilvántartást — a bizonylatokat, az
 * adódöntéseket, a fiskális sorokat. Most amíg ilyen van, a törlés
 * megtagadva; a kivezetés elveszi a hozzáférést és elfelejti a vevőket.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->owner = DB::connection('pgsql_owner');
});

it('számviteli nyilvántartással rendelkező bérlőt az owner sem törölhet', function () {
    $this->createBillingDocument($this->tenant->id, 'HUF');

    expect(fn () => $this->owner->table('tenants')->where('id', $this->tenant->id)->delete())
        ->toThrow(QueryException::class, 'accounting records');
});

it('nyilvántartás nélküli bérlő törölhető', function () {
    $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->exists())->toBeFalse();
});

it('élő előfizetéssel a kivezetés megtagad, és semmihez nem nyúl', function () {
    $customer = app(Customers::class)->create('Élő Ügyfél')->id;
    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF')->id;
    app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'fizetve');

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertFailed()
        ->expectsOutputToContain('live subscription');

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->value('offboarded_at'))->toBeNull()
        ->and(DB::table('customers')->where('id', $customer)->value('name'))->toBe('Élő Ügyfél');
});

it('a kivezetés elveszi a hozzáférést, és elfelejti a vevőket', function () {
    $customer = app(Customers::class)->create('Kilépő Ügyfél', 'kilepo@example.test')->id;

    DB::table('service_clients')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'client_id' => 'ventstudio',
        'name' => 'ventStudio', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('webhook_endpoints')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'url' => 'https://ventstudio.example.test/hook',
        'event_names' => '["payment.succeeded"]', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->value('offboarded_at'))->not->toBeNull()
        ->and(DB::table('service_clients')->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('webhook_endpoints')->where('active', true)->count())->toBe(0)
        ->and(DB::table('customers')->where('id', $customer)->value('name'))->toBe('[forgotten]')
        ->and(DB::table('maintenance_runs')->where('command', 'ventpay:offboard-tenant')->count())->toBe(1);
});

it('a kivezetés törli a bérlő `reasons` sorait is — azokat is, amiket egy ügyfél-felejtés nem ér el (koordinátori SHOULD 1)', function () {
    // A bérlő sora csak MEGJELÖLŐDIK (`offboarded_at`), nem törlődik — a
    // `tenants.id`-ra épülő cascade tehát SOHA nem sül el itt. Egy
    // gateway-fiók leállításának indoklása nem egy ügyfélhez köthető, így az
    // ügyfél-felejtés sem éri el: ezt magának a kivezetésnek kell törölnie.
    $reasonId = app(Reasons::class)
        ->store('gateway_account', (string) Str::uuid(), 'gateway_account.new_charges_stopped', 'Karbantartás a leállás előtt.');

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('reasons')->where('id', $reasonId)->exists())->toBeFalse();
});

it('a kivezetés a bérlő minden élő kártyafrissítő linkjét visszavonja (M7.6, ADR 0007)', function () {
    $customer = app(Customers::class)->create('Kilépő Ügyfél')->id;
    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF')->id;
    app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'fizetve');
    app(Subscriptions::class)->transition($subscription, SubscriptionState::Canceled, 'lemondta');
    app(CardUpdateLinks::class)
        ->issue($subscription, CardUpdateOrigin::Api);

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    $link = DB::table('card_update_links')->first();

    expect($link->revoked_at)->not->toBeNull()
        ->and($link->revoke_reason)->toBe('tenant_offboarded');
});

it('a kivezetés a bérlő minden élő bizonylatlinkjét visszavonja (M7.7, ADR 0007)', function () {
    $customer = app(Customers::class)->create('Kilépő Ügyfél')->id;
    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF')->id;
    app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'fizetve');
    app(Subscriptions::class)->transition($subscription, SubscriptionState::Canceled, 'lemondta');

    $now = now();
    $document = (string) Str::uuid();
    DB::table('billing_documents')->insert([
        'id' => $document, 'tenant_id' => $this->tenant->id, 'subscription_id' => $subscription,
        'customer_id' => $customer, 'status' => 'paid', 'currency' => 'HUF',
        'period_start' => $now, 'period_end' => $now->copy()->addMonth(), 'finalized_at' => $now,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $url = (string) app(DocumentLinks::class)->issue($document, DocumentLinkOrigin::Api)->url;

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    $link = DB::table('document_links')->first();

    expect($link->revoked_at)->not->toBeNull()
        ->and($link->revoke_reason)->toBe('tenant_offboarded');

    app(TenantContext::class)->forget();
    $this->withoutVite()->get('/p/invoice/'.substr($url, strrpos($url, '/') + 1))->assertNotFound();
});

it('másodszor futtatva sikeres, és nem ír újra semmit', function () {
    app(Customers::class)->create('Kilépő Ügyfél');

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])->assertSuccessful();
    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('0 customer(s) forgotten');
});

it('a megőrzés utáni purge kimondva átengedi a törlést', function () {
    $this->createBillingDocument($this->tenant->id, 'HUF');

    $this->owner->statement("select set_config('ventpay.retention_purge', 'on', false)");

    try {
        $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
    } finally {
        $this->owner->statement("select set_config('ventpay.retention_purge', '', false)");
    }

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->exists())->toBeFalse();
});

it('egy gateway_account_stops történettel rendelkező bérlő is törölhető megőrzési purge alatt — nincs „gyémánt" kaszkád-ütközés (PR #101 review, SHOULD 1)', function () {
    // A `gateway_account_stops` KÉT úton is a `tenants`-hez kötődik: a saját
    // `tenant_id`-ján (cascade) ÉS a `gateway_account_id`-n át, ami a
    // `gateway_accounts`-ra mutat, aminek SAJÁT `tenant_id`-ja is cascade-el.
    // Egy RESTRICT/NO ACTION itt — a bérlő törlésekor — csak akkor nem hibázik
    // feleslegesen, ha a kényszer az UTASÍTÁS VÉGÉRE halasztva ellenőriz, nem
    // azonnal: a `tenant_id` kaszkád mindkét táblát kiüríti, csak nem
    // garantáltan ugyanabban a pillanatban.
    $accountId = (string) Str::uuid();
    $this->owner->table('gateway_accounts')->insert([
        'id' => $accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_offboard', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->owner->table('gateway_account_stops')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'gateway_account_id' => $accountId,
        'event' => 'stopped', 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->owner->statement("select set_config('ventpay.retention_purge', 'on', false)");

    try {
        $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
    } finally {
        $this->owner->statement("select set_config('ventpay.retention_purge', '', false)");
    }

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->exists())->toBeFalse()
        ->and($this->owner->table('gateway_accounts')->where('id', $accountId)->exists())->toBeFalse()
        ->and($this->owner->table('gateway_account_stops')->where('gateway_account_id', $accountId)->exists())->toBeFalse();
});

it('az auditnapló és az adódöntés is megtartja a bérlőt', function (string $table) {
    $row = match ($table) {
        'audit_logs' => ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'actor_type' => 'system', 'action' => 'teszt', 'resource_type' => 'teszt', 'created_at' => now()],
        'tax_determinations' => ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'treatment' => 'outside_scope', 'rate_bps' => 0, 'reference' => '', 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()],
    };
    DB::table($table)->insert($row);

    expect(fn () => $this->owner->table('tenants')->where('id', $this->tenant->id)->delete())
        ->toThrow(QueryException::class, 'accounting records');
})->with(['audit_logs', 'tax_determinations']);

it('a trigger visszaállítja a hívó bérlő-változóját — a tranzakció többi része nem a törölt bérlőként fut', function () {
    $other = Tenant::create(['slug' => 'ures', 'name' => 'Üres', 'timezone' => 'Europe/Budapest']);

    $after = $this->owner->transaction(function () use ($other) {
        $this->owner->statement("select set_config('ventpay.tenant_id', ?, false)", [$this->tenant->id]);
        $this->owner->table('tenants')->where('id', $other->id)->delete();

        return $this->owner->selectOne("select current_setting('ventpay.tenant_id', true) as v")->v;
    });
    $this->owner->statement("select set_config('ventpay.tenant_id', '', false)");

    expect($after)->toBe($this->tenant->id);
});

it('a bérlők táblája nem ürthető TRUNCATE-tel', function () {
    expect(fn () => $this->owner->statement('truncate tenants cascade'))
        ->toThrow(QueryException::class, 'cannot be truncated');
});

it('ha egy vevő nem felejthető el, a kivezetés megtörténik, a vevő azonosítója kiíródik, és hibával lép ki', function () {
    $this->createBillingDocument($this->tenant->id, 'HUF');
    $stuck = (string) DB::table('billing_documents')->value('customer_id');
    app(Subscriptions::class)->transition((string) DB::table('subscriptions')->value('id'), SubscriptionState::Canceled, 'lemondta');

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertFailed()
        ->expectsOutputToContain($stuck);

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->value('offboarded_at'))->not->toBeNull()
        ->and(DB::table('customers')->where('id', $stuck)->whereNull('forgotten_at')->exists())->toBeTrue();
});

it('a munkatársak kikerülnek, és kivezetett bérlőbe senki nem léphet be', function () {
    DB::table('workspace_members')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'sso_sub' => 'sso-1',
        'email' => 'admin@example.test', 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])->assertSuccessful();

    expect(DB::table('workspace_members')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'tenant.offboarded')->count())->toBe(1);

    expect(fn () => app(ProvisionWorkspaceMember::class)(
        new SsoIdentity(subject: 'sso-1', email: 'admin@example.test', name: 'Admin', roles: ['admin'])
    ))->toThrow(TenantOffboarded::class);
});
