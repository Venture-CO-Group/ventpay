<?php

declare(strict_types=1);

use App\Modules\Billing\Application\RunBillingCycle;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Documents\NextInvoicePreview;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * HUMAN-QUEUE #73 (2/2): a számlázási lánc. Eddig a futást semmi nem
 * ütemezte, a véglegesítést semmi nem hívta, és az első terhelést semmi nem
 * indította — élesben egyetlen előfizetés sem számlázódott volna ki.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->customers = app(Customers::class);
    $this->payments = app(Payments::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $this->version = $version->id;

    $this->loadTaxRate('HU', 'standard', 2700);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function cycle_customer(string $name, bool $address = true, bool $card = true): string
{
    $customers = app(Customers::class);
    $id = $customers->create($name)->id;

    if ($address) {
        $customers->setBillingProfile($id, 'HUF', $customers->setBillingAddress($id, 'HU', '1011', 'Budapest', 'Fő utca 1.'));
    }

    if ($card) {
        $payments = app(Payments::class);
        $method = $payments->storePaymentMethod($id, 'pm_'.substr(md5($name), 0, 8), 'visa', '4242');
        $payments->acceptMandate($method->id, 'v1', 'Hozzájárulok.', 'HU');
    }

    return $id;
}

function cycle_subscription(string $customerId): string
{
    $subscription = test()->subscriptions->create($customerId, test()->version, 'HUF');
    test()->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function cycle_at(string $moment): array
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return app(RunBillingCycle::class)->handle(Carbon::now());
}

function cycle_document(string $subscriptionId): object
{
    return DB::table('billing_documents')->where('subscription_id', $subscriptionId)->first();
}

it('a futás, az adó, a véglegesítés és az első terhelés egy körben megy végig', function () {
    config()->set('ventpay.live.payments', true);
    $subscription = cycle_subscription(cycle_customer('Kovács Bt.'));

    $report = cycle_at('2026-04-01T00:05:00');

    $document = cycle_document($subscription);

    expect($report)->toMatchArray(['raised' => 1, 'finalized' => 1, 'charged' => 1])
        ->and((int) $document->total_minor)->toBe(39_370)
        ->and($document->status)->toBe('paid');

    $payments = DB::table('payments')->where('billing_document_id', $document->id)->get();

    expect($payments)->toHaveCount(1)
        ->and((int) $payments[0]->amount_minor)->toBe(39_370);
});

it('PAYMENTS_LIVE nélkül nem terhel — a null driver „sikere" nem pénz', function () {
    // A null gateway minden terhelésre sikert felel. Kapcsoló nélkül a lánc
    // pénz nélkül jelölne fizetettnek bizonylatokat.
    config()->set('ventpay.live.payments', false);
    $subscription = cycle_subscription(cycle_customer('Kovács Bt.'));

    $report = cycle_at('2026-04-01T00:05:00');

    expect($report['charged'])->toBe(0)
        ->and(cycle_document($subscription)->status)->toBe('open')
        ->and(DB::table('payments')->count())->toBe(0);
});

it('kétszer futtatva egy bizonylat, egy fizetés', function () {
    config()->set('ventpay.live.payments', true);
    $subscription = cycle_subscription(cycle_customer('Kovács Bt.'));

    cycle_at('2026-04-01T00:05:00');
    $second = cycle_at('2026-04-01T01:05:00');

    expect($second)->toMatchArray(['raised' => 0, 'finalized' => 0, 'charged' => 0])
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->count())->toBe(1)
        ->and(DB::table('payments')->count())->toBe(1);
});

it('a felülvizsgálatra váró draftot a következő kör újraértékeli, amint az adat megvan', function () {
    config()->set('ventpay.live.payments', true);
    $customer = cycle_customer('Cím Nélküli Kft.', address: false);
    $subscription = cycle_subscription($customer);

    $first = cycle_at('2026-04-01T00:05:00');

    expect($first)->toMatchArray(['raised' => 1, 'finalized' => 0, 'charged' => 0])
        ->and(cycle_document($subscription)->tax_review_reason)->toBe('insufficient_evidence');

    // Az ügyfél megadja a címét.
    $this->customers->setBillingProfile($customer, 'HUF', $this->customers->setBillingAddress($customer, 'HU', '1011', 'Budapest', 'Fő utca 1.'));

    $second = cycle_at('2026-04-01T01:05:00');
    $document = cycle_document($subscription);

    expect($second)->toMatchArray(['reassessed' => 1, 'finalized' => 1, 'charged' => 1])
        ->and($document->tax_review_reason)->toBeNull()
        ->and((int) $document->tax_minor)->toBe(8_370)
        ->and((int) $document->total_minor)->toBe(39_370)
        ->and((int) DB::table('billing_document_lines')->where('billing_document_id', $document->id)->sum('tax_amount_minor'))->toBe(8_370)
        ->and(DB::table('tax_determinations')->where('billing_document_id', $document->id)->value('treatment'))->toBe('domestic')
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->count())->toBe(1);
});

it('ami továbbra sem dönthető el, draft marad, és nem ír döntést', function () {
    $subscription = cycle_subscription(cycle_customer('Cím Nélküli Kft.', address: false));

    cycle_at('2026-04-01T00:05:00');
    $second = cycle_at('2026-04-01T01:05:00');

    expect($second['reassessed'])->toBe(0)
        ->and(cycle_document($subscription)->status)->toBe('draft')
        ->and(DB::table('tax_determinations')->count())->toBe(0);
});

it('használható fizetési mód nélkül a bizonylat nyitott marad, terhelés nélkül', function () {
    config()->set('ventpay.live.payments', true);
    $subscription = cycle_subscription(cycle_customer('Kártya Nélküli Kft.', card: false));

    $report = cycle_at('2026-04-01T00:05:00');

    expect($report)->toMatchArray(['finalized' => 1, 'charged' => 0, 'no_method' => 1])
        ->and(cycle_document($subscription)->status)->toBe('open');

    // HUMAN-QUEUE #76 (a): somebody is told, once per document — the next
    // hourly run finds the same document and stays quiet.
    cycle_at('2026-04-01T01:05:00');

    $told = DB::table('outbox_events')->where('name', 'billing_document.awaiting_payment_method')->get(['payload']);
    expect($told)->toHaveCount(1)
        ->and(json_decode((string) $told[0]->payload, true)['billing_document_id'])->toBe(cycle_document($subscription)->id);
});

it('amin már volt fizetési kísérlet, azt a lánc nem terheli újra — az a dunningé', function () {
    // Az első kör kapcsoló nélkül fut: véglegesít, de nem terhel.
    config()->set('ventpay.live.payments', false);
    $customer = cycle_customer('Kovács Bt.');
    $subscription = cycle_subscription($customer);

    cycle_at('2026-04-01T00:05:00');
    $document = cycle_document($subscription);

    // Közben egy kísérlet elbukott rajta (a dunning útja indult el).
    DB::table('payments')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $document->id,
        'customer_id' => $customer, 'payment_method_id' => $this->payments->usablePaymentMethodFor($customer),
        'state' => 'failed', 'amount_minor' => 39_370, 'currency' => 'HUF', 'failure_code' => 'insufficient_funds',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    config()->set('ventpay.live.payments', true);
    $report = cycle_at('2026-04-01T01:05:00');

    expect($report['charged'])->toBe(0)
        ->and(DB::table('payments')->where('billing_document_id', $document->id)->count())->toBe(1);
});

it('a lánc óránként ütemezve van, átfedés nélkül', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'ventpay:bill'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue()
        ->and($events->first()->onOneServer)->toBeTrue();
});

it('az ablakon kívüli, soha nem terhelt bizonylatot nem terheli, de megszámolja', function () {
    config()->set('ventpay.live.payments', false);
    $subscription = cycle_subscription(cycle_customer('Régi Kft.'));

    cycle_at('2026-04-01T00:05:00');

    config()->set('ventpay.live.payments', true);
    $report = cycle_at('2026-04-20T00:05:00');

    expect($report['outside_window'])->toBe(1)
        ->and(DB::table('payments')->count())->toBe(0)
        ->and(cycle_document($subscription)->status)->toBe('open');
});

it('a visszaengedés a leállás alatt véglegesített, ablakon kívülre csúszott bizonylatot is megterheli — megnyúlt ablak (HUMAN-QUEUE #95 b)', function () {
    // VALÓDI szolgáltató, a leállított fiókéval EGYEZŐ (PR #101 review,
    // BLOCKING B2) — a `GatewayStopHistory` a terhelő driverre szűr, tehát
    // a leállásnak ezen kell lennie, nem egy a null driver mellett
    // véletlenül jelenlévő, terheléstől független fiókon.
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', '');  // no test-mode key yet: test mode would charge (#109 b)
    config()->set('ventpay.live.payments', false);

    $subscription = cycle_subscription(cycle_customer('Leállt Kft.'));

    // Véglegesítve, de PAYMENTS_LIVE nélkül nem terhelve.
    cycle_at('2026-04-01T00:05:00');

    config()->set('ventpay.billing.first_charge_window_days', 7);

    // A gateway-fiók rögtön a véglegesítés után leáll, és 18 napig marad
    // leállítva — enélkül a sima 7 napos ablak régen bezárult volna, mire
    // visszaengedik.
    $accountId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_test123', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $switch = app(GatewayAccountSwitch::class);

    Carbon::setTestNow(Carbon::parse('2026-04-01T01:00:00', 'Europe/Budapest'));
    $switch->stopNewCharges($accountId, 'karbantartás');

    Carbon::setTestNow(Carbon::parse('2026-04-19T00:00:00', 'Europe/Budapest'));
    $switch->resumeNewCharges($accountId, 'vége a karbantartásnak');

    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_test_placeholder');

    // A bizonylat teljes összege 39 370 HUF (31 000 + 27% ÁFA) — a Stripe
    // válasz ezt adja vissza, a szolgáltató saját (x100) ábrázolásában; a
    // megosztott `payment_intent_succeeded` fixtúra egy ÁFA NÉLKÜLI,
    // 31 000-es összegre szól (`ScaAndMitTest`'s `untaxed_customer()`), ami
    // itt `GatewayContradiction`-t dobna.
    Http::fake(['api.stripe.com/*' => Http::response([
        'id' => 'pi_3Oq1aB2eZvKYlo2C0abcdefg',
        'object' => 'payment_intent',
        'amount' => 3_937_000,
        'amount_received' => 3_937_000,
        'currency' => 'huf',
        'status' => 'succeeded',
        'client_secret' => 'example-client-secret-placeholder',
        'livemode' => false,
        'created' => 1_772_409_600,
    ])]);

    // Tizenkilenc nappal a véglegesítés után — a sima ablakon kívül, a
    // leállással megnyújtva még benne.
    $report = cycle_at('2026-04-20T00:05:00');

    expect($report)->toMatchArray(['charged' => 1, 'outside_window' => 0])
        ->and(cycle_document($subscription)->status)->toBe('paid');
});

it('egy RÉGI, lezárult leállás, amit a bizonylat ablaka NEM fed át, nem terhel — a 20 napos bizonylatot nem mentheti meg egy rég véget ért leállás (HUMAN-QUEUE #95 b; PR #101 review, BLOCKING B1 negative test 1)', function () {
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', '');  // no test-mode key yet: test mode would charge (#109 b)
    config()->set('ventpay.live.payments', false);

    $accountId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_test456', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $switch = app(GatewayAccountSwitch::class);

    // Egy RÉGI, lezárult leállás — jóval a bizonylat véglegesítése ELŐTT
    // kezdődött és végződött is. TIZENNÉGY NAPOS, nem rövid (PR #101 review,
    // 2. kör SHOULD 2): a RÉGI, hibás kód — ami a teljes bérlő-történet
    // összesített leállás-idejét vonta le a sima hét napos ablakból,
    // DOKUMENTUMONKÉNTI átfedés nélkül — ezt a 14 napot ugyanúgy levonta
    // volna a véglegesítéstől számított hét napos ablakból (`2026-04-13` −
    // 14 nap = `2026-03-30`), ami a `2026-04-01`-i véglegesítést ÉPP
    // terhelhetővé tette volna — négy nappal a régi kód alatt ez a teszt nem
    // tudta volna megkülönböztetni a hibás és a javított viselkedést.
    Carbon::setTestNow(Carbon::parse('2026-01-01T00:00:00', 'Europe/Budapest'));
    $switch->stopNewCharges($accountId, 'nagyon régi karbantartás');
    Carbon::setTestNow(Carbon::parse('2026-01-15T00:00:00', 'Europe/Budapest'));
    $switch->resumeNewCharges($accountId, 'nagyon régi karbantartás vége');

    // Vissza a megszokott kiindulóponthoz (`beforeEach`) — a leállás dátumos
    // manipulációja ne tolja el, mikortól számít a bizonylat időszaka.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $subscription = cycle_subscription(cycle_customer('Régi Leállás Kft.'));

    config()->set('ventpay.billing.first_charge_window_days', 7);
    cycle_at('2026-04-01T00:05:00');

    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_test_placeholder');

    // Húsz nappal a véglegesítés után — a 7 napos ablakon kívül, és a
    // januári leállás a bizonylat `[finalized_at, at]` ablakával SOHA nem
    // fedett át, tehát nem nyújtja meg semmivel.
    $report = cycle_at('2026-04-20T00:05:00');

    expect($report)->toMatchArray(['charged' => 0, 'outside_window' => 1])
        ->and(DB::table('payments')->count())->toBe(0)
        ->and(cycle_document($subscription)->status)->toBe('open');
});

it('egy olyan leállás, ami a véglegesítés ELŐTT ért véget, nem nyújt semmit — a terhelés az ablak szélén, meghosszabbítás nélkül bukik (HUMAN-QUEUE #95 b; PR #101 review, BLOCKING B1 negative test 2)', function () {
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', '');  // no test-mode key yet: test mode would charge (#109 b)
    config()->set('ventpay.live.payments', false);

    $accountId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_test789', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $switch = app(GatewayAccountSwitch::class);

    // A leállás VÉGET ÉR a véglegesítés előtt két nappal — tehát a
    // dokumentum `[finalized_at, at]` ablakával nem fedhet át semennyit.
    Carbon::setTestNow(Carbon::parse('2026-03-29T00:00:00', 'Europe/Budapest'));
    $switch->stopNewCharges($accountId, 'karbantartás');
    Carbon::setTestNow(Carbon::parse('2026-03-30T00:00:00', 'Europe/Budapest'));
    $switch->resumeNewCharges($accountId, 'karbantartás vége');

    // Vissza a megszokott kiindulóponthoz (`beforeEach`) — a leállás dátumos
    // manipulációja ne tolja el, mikortól számít a bizonylat időszaka.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $subscription = cycle_subscription(cycle_customer('Előtte Leállt Kft.'));

    config()->set('ventpay.billing.first_charge_window_days', 7);
    cycle_at('2026-04-01T00:05:00');

    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_test_placeholder');

    // Pontosan az ablak szélén túl, meghosszabbítás nélkül: a sima 7 nap a
    // 2026-04-08T00:05-kor járna le, tehát a 09-i kör már kívül esik.
    $report = cycle_at('2026-04-09T00:05:00');

    expect($report)->toMatchArray(['charged' => 0, 'outside_window' => 1])
        ->and(DB::table('payments')->count())->toBe(0)
        ->and(cycle_document($subscription)->status)->toBe('open');
});

it('ha az ok változik, az audit rögzíti', function () {
    $customer = cycle_customer('Cím Nélküli Kft.', address: false);
    $subscription = cycle_subscription($customer);

    cycle_at('2026-04-01T00:05:00');

    // Most van cím, de a kulcs eltűnt: az ok insufficient_evidence → no_rate.
    $this->customers->setBillingProfile($customer, 'HUF', $this->customers->setBillingAddress($customer, 'HU', '1011', 'Budapest', 'Fő utca 1.'));
    $this->clearTaxRates();

    cycle_at('2026-04-01T01:05:00');

    $audit = DB::table('audit_logs')->where('action', 'billing_document.tax_review_changed')->get();

    expect(cycle_document($subscription)->tax_review_reason)->toBe('no_rate')
        ->and($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->changes, true))->toMatchArray([
            'previous_review_reason' => 'insufficient_evidence',
            'review_reason' => 'no_rate',
        ]);
});

it('a pontosan az ablak szélén véglegesített bizonylatot még terheli', function () {
    config()->set('ventpay.live.payments', false);
    $subscription = cycle_subscription(cycle_customer('Határ Kft.'));

    cycle_at('2026-04-01T00:05:00');

    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.billing.first_charge_window_days', 7);
    // Az időszak 04-01 00:00-kor zárult, a véglegesítés 00:05-kor volt. Hét
    // nappal később, 00:00-kor az ablak alsó széle épp az időszak vége —
    // `>=`, tehát még benne van (a véglegesítés órája is).
    $report = cycle_at('2026-04-08T00:00:00');

    expect($report['charged'])->toBe(1)
        ->and(cycle_document($subscription)->status)->toBe('paid');
});

it('egy bizonylat hibája nem állítja meg a bérlő többi bizonylatát', function () {
    $good = cycle_subscription(cycle_customer('Jó Kft.'));
    $bad = cycle_subscription(cycle_customer('Rossz Kft.'));

    // Az első kör felveti mindkettőt, de a véglegesítés előtt elrontjuk az
    // egyik sorainak adóját — a finalize() ezt megtagadja.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now()->startOfHour());
    DB::table('billing_document_lines')->where('billing_document_id', cycle_document($bad)->id)->update(['tax_amount_minor' => 1]);

    $report = cycle_at('2026-04-01T00:10:00');

    expect($report['finalized'])->toBe(1)
        ->and($report['failed'])->toBe(1)
        ->and(cycle_document($good)->status)->toBe('open')
        ->and(cycle_document($bad)->status)->toBe('draft');
});

it('a #73 előtti, döntés nélküli draftot felülvizsgálatra viszi, nem bukik el rajta óránként', function () {
    $customer = cycle_customer('Régi Draft Kft.', address: false);
    $subscription = cycle_subscription($customer);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now()->startOfHour());

    // Ahogy a #73 előtt született: nulla adó, döntés és ok nélkül.
    DB::table('billing_documents')->where('id', cycle_document($subscription)->id)->update(['tax_review_reason' => null]);
    $this->customers->setBillingProfile($customer, 'HUF', $this->customers->setBillingAddress($customer, 'HU', '1011', 'Budapest', 'Fő utca 1.'));

    $report = cycle_at('2026-04-01T01:05:00');

    expect($report)->toMatchArray(['reassessed' => 1, 'finalized' => 1, 'failed' => 0])
        ->and((int) cycle_document($subscription)->tax_minor)->toBe(8_370);
});

it('egy bérlő hibája nem állítja meg a többit, és a parancs hibával lép ki', function () {
    $alpha = $this->tenant;
    $alphaSubscription = cycle_subscription(cycle_customer('Alfa Ügyfél'));

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);

    $real = app(BillingRun::class);
    app()->instance(BillingRun::class, new class($real, $beta->id) implements BillingRun
    {
        public function __construct(private BillingRun $inner, private string $failing) {}

        public function execute(Carbon $scheduledFor): int
        {
            if (app(TenantContext::class)->id() === $this->failing) {
                throw new RuntimeException('a teszt szerint ez a bérlő elromlott');
            }

            return $this->inner->execute($scheduledFor);
        }

        public function previewNext(string $subscriptionId): ?NextInvoicePreview
        {
            return $this->inner->previewNext($subscriptionId);
        }
    });

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));

    $this->artisan('ventpay:bill')->assertFailed();

    $this->context->bind($alpha->id, Mode::Test);
    expect(cycle_document($alphaSubscription)->status)->toBe('open');
});

it('a régen lezárt időszak bizonylatát ma véglegesítve sem terheli — az ablak az időszak végére is vonatkozik', function () {
    // Egy #73 előtti draft, ami hónapokkal később kap adót: a finalized_at
    // friss, az időszak régi. Csak a véglegesítés órája szerint terhelnénk.
    $customer = cycle_customer('Régi Időszak Kft.', address: false);
    $subscription = cycle_subscription($customer);

    config()->set('ventpay.live.payments', false);
    cycle_at('2026-04-01T00:05:00');

    $this->customers->setBillingProfile($customer, 'HUF', $this->customers->setBillingAddress($customer, 'HU', '1011', 'Budapest', 'Fő utca 1.'));

    config()->set('ventpay.live.payments', true);
    $report = cycle_at('2026-06-15T00:05:00');

    $document = DB::table('billing_documents')->where('subscription_id', $subscription)->orderBy('period_start')->first();

    expect($document->status)->toBe('open')
        ->and(DB::table('payments')->where('billing_document_id', $document->id)->count())->toBe(0)
        ->and($report['outside_window'])->toBeGreaterThanOrEqual(1);
});

// A hiányzó véglegesítési dátum elleni védekező teszt a maga, két VALÓDI
// kapcsolatot igénylő fájljában él — `OpenSubscriptionDocumentsGuardTest.php`
// —, mert a kényszer ideiglenes levétele az OWNER kapcsolaton fut, ez a fájl
// pedig tranzakcióban, az alkalmazás-szerepen (PR #101 review, round 2 NIT).

// HUMAN-QUEUE #80 (a): a kivezetett bérlő számlázási lánc-kihagyása a maga
// dedikált, tranzakció nélküli tesztjében él —
// `tests/Feature/Billing/OffboardedTenantBillingTest.php` —, mert a kivezetés
// jelzőjét csak az OWNER kapcsolat írhatja, és egy másik kapcsolat nem látja
// ennek a fájlnak a (visszagörgetett) tranzakciójában még el nem köteleződött
// bérlő-sort.

it('teszt módban (kapcsoló nélkül, Stripe test kulccsal) a futás terhel (#109 b)', function () {
    // Owner decision 2026-10-12: with a test-mode key the whole life cycle runs,
    // charging included — the Stripe test account moves no real money.
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_test_placeholder');
    Http::fake(['api.stripe.com/*' => Http::response([
        'id' => 'pi_3Oq1aB2eZvKYlo2C0abcdefg',
        'object' => 'payment_intent',
        'amount' => 3_937_000,
        'amount_received' => 3_937_000,
        'currency' => 'huf',
        'status' => 'succeeded',
        'client_secret' => 'example-client-secret-placeholder',
        'livemode' => false,
        'created' => 1_772_409_600,
    ])]);
    // The tenant's Stripe TEST account, as gateway sync records it.
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_test123', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $subscription = cycle_subscription(cycle_customer('Teszt Mód Kft.'));

    $report = cycle_at('2026-04-01T00:05:00');

    expect($report['charged'])->toBe(1)
        ->and(cycle_document($subscription)->status)->toBe('paid');
});

it('teszt módban a Null driverrel továbbra sem terhel', function () {
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.driver', 'null');
    $subscription = cycle_subscription(cycle_customer('Null Kft.'));

    $report = cycle_at('2026-04-01T00:05:00');

    expect($report['charged'])->toBe(0)
        ->and(cycle_document($subscription)->status)->toBe('open');
});
