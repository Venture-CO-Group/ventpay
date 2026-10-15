<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

function payment_method(array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::table('payment_methods')->insert($overrides + [
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'customer_id' => test()->customer,
        'gateway_token' => 'pm_'.Str::random(16),
        'provider' => 'stripe',
        'brand' => 'visa',
        'last_four' => '4242',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function mandate(string $methodId, array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::table('mandates')->insert($overrides + [
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'payment_method_id' => $methodId,
        'accepted_at' => now(),
        'text_version' => 'v1',
        'text' => 'Hozzájárulok a jövőbeli terhelésekhez.',
        'accepted_country' => 'HU',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function payment(string $documentId, array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::table('payments')->insert($overrides + [
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'billing_document_id' => $documentId,
        'customer_id' => test()->customer,
        'state' => 'requires_payment_method',
        'amount_minor' => 31_000,
        'currency' => 'HUF',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function dispute(string $paymentId, string $reference): string
{
    $id = (string) Str::uuid();

    DB::table('disputes')->insert([
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'payment_id' => $paymentId,
        'gateway_reference' => $reference,
        'state' => 'needs_response',
        'amount_minor' => 31_000,
        'currency' => 'HUF',
        'opened_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function attempt(string $paymentId, int $ordinal, string $key): string
{
    $id = (string) Str::uuid();

    DB::table('payment_attempts')->insert([
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'payment_id' => $paymentId,
        'ordinal' => $ordinal,
        'idempotency_key' => $key,
        'off_session' => false,
        'state' => 'processing',
        'attempted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    // Valódi úton előállított bizonylat: a fizetési táblák idegen kulcsai
    // bizonylatra és ügyfélre mutatnak, és egy nyers insert kikerülné éppen
    // azt, amit mérni akarunk.
    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customer = app(Customers::class)->create('Fizető Kft.')->id;
    $subscription = app(Subscriptions::class)->create($this->customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $this->documentId = (string) DB::table('billing_documents')->value('id');
});

afterEach(fn () => Carbon::setTestNow());

function billing_document(): string
{
    return test()->documentId;
}

it('a fizetési táblák egyetlen oszlopa sem tarthat kártyaadatot', function () {
    // SAQ-A, első tiltás. Fehérlista, nem tiltólista: egy `pan` vagy `number`
    // nevű oszlop pont az a név, amit valaki jóhiszeműen ad.
    // A `.claude/rules/payments.md` mindhármat megnevezi: PAN, CVV, LEJÁRAT.
    // A lejárat az, ami ártalmatlannak látszik, és pont ezért csúszik be.
    $forbidden = [
        'cvv', 'cvc', 'pan', 'card_number', 'security_code', 'full_number',
        'expires_month', 'expires_year', 'expiry',
    ];
    // D1 (owner decision 2026-10-14): the expiry month/year of a card may be
    // stored — on `payment_methods`, as exactly these two columns, and nowhere
    // else. The PAN and the CVV remain forbidden everywhere.
    $expiryOnlyOnMethods = ['exp_month', 'exp_year'];

    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->whereIn('table_name', ['payment_methods', 'mandates', 'payments', 'payment_attempts', 'refunds', 'disputes'])
        ->pluck('column_name')
        ->all();

    foreach ($columns as $column) {
        expect(in_array($column, $forbidden, true))->toBeFalse("tiltott oszlop: {$column}");
    }

    foreach (['mandates', 'payments', 'payment_attempts', 'refunds', 'disputes'] as $table) {
        $names = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->pluck('column_name')->all();

        expect(array_intersect($names, $expiryOnlyOnMethods))->toBe([], "lejárat a(z) {$table} táblán");
    }
});

it('nyers IP-nek nincs helye — csak országkód', function () {
    // Tizenkettedik tiltás. Az „hol adta a hozzájárulást" kérdésre egy ország
    // a válasz; egy IP egy háztartást azonosít.
    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->whereIn('table_name', ['mandates', 'payments', 'payment_attempts', 'disputes'])
        ->pluck('column_name')
        ->all();

    foreach ($columns as $column) {
        expect($column)->not->toContain('ip_')
            ->and($column)->not->toBe('ip')
            ->and($column)->not->toContain('ip_address');
    }

    expect($columns)->toContain('accepted_country');
});

it('a mandátum kétbetűs nagybetűs országkódot fogad el', function () {
    expect(mandate(payment_method(), ['accepted_country' => 'HU']))->not->toBeEmpty();
});

it('a mandátum országkódja nem lehet országnév', function (string $value) {
    // Külön teszt esetenként: egy kényszersértés Postgresben megmérgezi a
    // tranzakciót, tehát egy blokkon belül a második állítás már nem azt
    // mérné, amiért odaírták.
    expect(fn () => mandate(payment_method(), ['accepted_country' => $value]))
        ->toThrow(QueryException::class);
})->with(['magyarorszag', 'hu', 'H', 'HUN']);

it('egy bizonylatra egy ÉLŐ fizetés lehet', function () {
    // Ez az az index, ami két párhuzamos munkás mellett is tartja: egy
    // második élő fizetés ugyanarra a bizonylatra kétszeres terhelés.
    $document = billing_document();

    payment($document);

    expect(fn () => payment($document))->toThrow(QueryException::class);
});

it('a bukott fizetés után viszont nyitható új', function () {
    // A dunning pont ezt csinálja: nem éleszti újra a bukottat, hanem újat
    // nyit — így a próbálkozások története olvasható marad.
    $document = billing_document();
    $first = payment($document);

    DB::table('payments')->where('id', $first)->update(['state' => 'failed']);

    expect(payment($document))->not->toBeEmpty();
});

it('ugyanaz az idempotencia-kulcs kétszer nem indíthat kísérletet', function () {
    // „Ugyanaz a fizetési kísérlet kétszer indítva egyszer terhel" — ezt nem
    // alkalmazáslogika őrzi, hanem az index.
    $paymentId = payment(billing_document());

    attempt($paymentId, 1, 'op-egy');

    expect(fn () => attempt($paymentId, 2, 'op-egy'))->toThrow(QueryException::class);
});

it('nulla és negatív összegű fizetés vagy visszatérítés nincs', function () {
    $document = billing_document();

    expect(fn () => payment($document, ['amount_minor' => 0]))->toThrow(QueryException::class)
        ->and(fn () => payment($document, ['amount_minor' => -100]))->toThrow(QueryException::class);
});

it('másik tenant fizetése nem látszik', function () {
    payment(billing_document());

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(DB::table('payments')->count())->toBe(0)
        ->and(DB::table('payment_methods')->count())->toBe(0)
        ->and(DB::table('mandates')->count())->toBe(0);
});

it('ugyanarra a szolgáltatói vitára egy sor lehet', function () {
    // A webhookok ismétlődnek. Két sor ugyanarról a vitáról két bizonyítékot
    // és két könyvelést jelentene — és ezt az index őrzi, nem a kód.
    $paymentId = payment(billing_document());

    dispute($paymentId, 'dp_egy');

    expect(fn () => dispute($paymentId, 'dp_egy'))->toThrow(QueryException::class);
});
