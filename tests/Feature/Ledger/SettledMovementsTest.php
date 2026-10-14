<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A rekonciliáció olvasómodellje: mi mozdult, ELŐJELLEL.
 *
 * Az előjel az, amit csak ez a modul tud hozzátenni, és pont ezért nem
 * olvashat a rekonciliáció nyersen a három táblából. Abszolút értékként
 * összegezve egy hónap pont a visszatérítések KÉTSZERESÉVEL tér el a
 * szolgáltatótól — ami rendszerszintű szolgáltatói hibának néz ki, nem a mi
 * számtanunknak, és valaki egy napot tölt vele.
 *
 * Végig a valódi úton, nyers insert nélkül: a fizetések tábláját idegen
 * kulcsok kötik egy bizonylathoz és egy ügyfélhez, és egy kézzel odaírt sor
 * pont azt a szerkezetet kerülné meg, amiről az állítás szól.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);

    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(31_000, $this->huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customer = untaxed_customer(app(Customers::class)->create('Fizető Kft.')->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $this->documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($this->documentId);

    $this->payments = app(Payments::class);
    $this->method = $this->payments->storePaymentMethod($customer, 'pm_teszt', 'visa', '4242');

    $this->from = Carbon::parse('2026-03-01T00:00:00Z');
    $this->until = Carbon::parse('2026-05-01T00:00:00Z');
    $this->movements = app(SettledMovements::class);
});

afterEach(fn () => Carbon::setTestNow());

it('a rendezett fizetés pozitív mozgás', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $movements = $this->movements->between($this->from, $this->until, $this->huf);

    expect($movements)->toHaveCount(1)
        ->and($movements[0]->gatewayReference)->toBe($payment->gatewayReference)
        ->and($movements[0]->type)->toBe(BalanceTransactionType::Charge)
        ->and($movements[0]->amount->amountMinor)->toBe(31_000);
});

it('a visszatérítés NEGATÍV mozgás — ez az egész olvasómodell indoka', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $this->payments->refund($payment->id, Money::of(10_000, $this->huf), 'requested_by_customer', 'ticket-1');

    $movements = $this->movements->between($this->from, $this->until, $this->huf);

    $total = array_sum(array_map(fn ($m): int => $m->amount->amountMinor, $movements));

    expect($movements)->toHaveCount(2)
        // 31 000 be, 10 000 vissza. Abszolút értékként 41 000 lenne — épp a
        // visszatérítés kétszeresével több.
        ->and($total)->toBe(21_000);
});

it('a rendezetlen fizetés nem mozgás', function () {
    // A Null driver mindent rendez, ezért itt a rendezés UTÁNI állapotot
    // mozdítjuk el: egy fizetés, ami a szolgáltatónál még nem zárult le,
    // semmit nem mozgatott — beleszámolva minden nyitott 3DS-kihívás eltérés
    // lenne, és a listát senki nem nézné.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    DB::table('payments')->where('id', $payment->id)->update([
        'state' => 'requires_action',
        'settled_at' => null,
    ]);

    expect($this->movements->between($this->from, $this->until, $this->huf))->toBe([]);
});

it('az ablakon kívüli mozgás nem számít bele', function () {
    $this->payments->payDocument($this->documentId, $this->method->id);

    $earlier = Carbon::parse('2026-01-01T00:00:00Z');

    expect($this->movements->between($earlier, $earlier->copy()->addMonth(), $this->huf))->toBe([]);
});

it('a más devizájú mozgás nem keveredik bele', function () {
    // Minden rekonciliáció egy devizára szól: két deviza minor unitjait
    // összeadva a végösszeg semmit nem jelent.
    $this->payments->payDocument($this->documentId, $this->method->id);

    expect($this->movements->between($this->from, $this->until, new Currency('EUR', 2)))->toBe([]);
});

it('a vita a MEGNYITÁSKOR mozgat pénzt, nem a lezáráskor', function () {
    // A szolgáltató a vita létrehozásakor vonja le az összeget — ez a negatív
    // adjustment a könyvén. Az elvesztés semmit nem mozdít: a pénz hetekkel
    // korábban elment.
    //
    // Az állapotra (`lost`) és a `resolved_at`-re kötve minden vitás fizetés
    // HÁROM hamis tételt adott volna: hiányzó eseményt a megnyitás napján (a
    // szolgáltató mozgatott, mi nem mutattunk semmit), ismeretlen tranzakciót
    // a lezárás napján (mi mutattunk, ő nem mozgatott), megnyert vitánál pedig
    // hiányzó eseményt a visszatérítésre, mert a megnyert vita ki sem került
    // az olvasómodellből.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $this->payments->openDispute(
        $payment->id,
        'dp_1',
        DisputeState::NeedsResponse,
        Money::of(31_000, $this->huf),
        DisputeReason::Fraudulent,
        openedAt: Carbon::parse('2026-04-10T10:00:00Z'),
    );

    $april = $this->movements->between(
        Carbon::parse('2026-04-01T00:00:00Z'),
        Carbon::parse('2026-05-01T00:00:00Z'),
        $this->huf,
    );

    $disputes = array_values(array_filter(
        $april,
        fn ($m): bool => $m->type === BalanceTransactionType::Dispute,
    ));

    // Még el sem dőlt, a pénz viszont már ment.
    expect($disputes)->toHaveCount(1)
        ->and($disputes[0]->gatewayReference)->toBe('dp_1')
        ->and($disputes[0]->amount->amountMinor)->toBe(-31_000);
});

it('az elvesztés nem mozgat semmit — a pénz már elment', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $this->payments->openDispute(
        $payment->id,
        'dp_1',
        DisputeState::NeedsResponse,
        Money::of(31_000, $this->huf),
        DisputeReason::Fraudulent,
        openedAt: Carbon::parse('2026-03-10T10:00:00Z'),
    );

    $this->payments->advanceDispute(
        (string) DB::table('disputes')->value('id'),
        DisputeState::Lost,
        resolvedAt: Carbon::parse('2026-04-10T10:00:00Z'),
    );

    // Áprilisban — ahol a lezárás történt — nincs vita-mozgás.
    $april = $this->movements->between(
        Carbon::parse('2026-04-01T00:00:00Z'),
        Carbon::parse('2026-05-01T00:00:00Z'),
        $this->huf,
    );

    expect(array_filter($april, fn ($m): bool => $m->type !== BalanceTransactionType::Charge))->toBe([]);

    // Márciusban, ahol megnyílt, igen.
    $march = $this->movements->between(
        Carbon::parse('2026-03-01T00:00:00Z'),
        Carbon::parse('2026-04-01T00:00:00Z'),
        $this->huf,
    );

    $opened = array_values(array_filter(
        $march,
        fn ($m): bool => $m->type === BalanceTransactionType::Dispute,
    ));

    expect($opened)->toHaveCount(1)
        ->and($opened[0]->amount->amountMinor)->toBe(-31_000);
});

it('a MEGNYERT vita visszahozza a pénzt — saját mozgásként, a saját napján', function () {
    // Külön mozgás, nem a megnyitás nettózása: egy egyik hónapban megnyitott,
    // másikban megnyert vita különben mindkettőből eltűnne.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $this->payments->openDispute(
        $payment->id,
        'dp_1',
        DisputeState::NeedsResponse,
        Money::of(31_000, $this->huf),
        DisputeReason::Fraudulent,
    );

    // A SZOLGÁLTATÓ feloldási pillanata, nem a miénk: a mozgás azon a napon
    // van a szolgáltató könyvén, és a rekonciliáció arra ablakoz.
    $this->payments->advanceDispute(
        (string) DB::table('disputes')->value('id'),
        DisputeState::Won,
        resolvedAt: Carbon::parse('2026-04-10T10:00:00Z'),
    );

    $april = $this->movements->between(
        Carbon::parse('2026-04-01T00:00:00Z'),
        Carbon::parse('2026-05-01T00:00:00Z'),
        $this->huf,
    );

    $reversals = array_values(array_filter(
        $april,
        fn ($m): bool => $m->type === BalanceTransactionType::DisputeReversal,
    ));

    expect($reversals)->toHaveCount(1)
        ->and($reversals[0]->gatewayReference)->toBe('dp_1')
        ->and($reversals[0]->amount->amountMinor)->toBe(31_000);
});

it('a fizetés a SZOLGÁLTATÓ óráján van datálva, nem a miénken', function () {
    // A rekonciliáció a szolgáltató könyvének egy ablakát veti össze a mi
    // ugyanabban az ablakban datált sorainkkal. Egy fizetés, amit a
    // szolgáltató 23:58-ra időzít, mi pedig 00:03-kor írunk le — sorbaállt
    // webhook, holtlevélből újrajátszás, egy forgalmas perc —, két különböző
    // ablakba esik: hiányzó esemény az egyikben, ismeretlen tranzakció a
    // másikban, egyetlen helyes fizetésre.
    $providerMoment = Carbon::parse('2026-03-31T23:58:00Z');

    Http::fake(['api.stripe.com/v1/payment_intents' => Http::response([
        'id' => 'pi_kesei',
        'object' => 'payment_intent',
        'amount' => 3_100_000,
        'currency' => 'huf',
        'status' => 'succeeded',
        'livemode' => false,
        // Az intent LÉTREHOZÁSA korábbi — ez az, amit nem szabad datálásra
        // használni: egy 3DS-fizetésnél a kettő a vevő kihívásának két
        // oldalán van, és akár két különböző hónapban.
        'created' => $providerMoment->copy()->subHour()->getTimestamp(),
        'latest_charge' => [
            'id' => 'ch_kesei',
            'object' => 'charge',
            'created' => $providerMoment->getTimestamp(),
            'balance_transaction' => [
                'id' => 'txn_kesei',
                'object' => 'balance_transaction',
                // A pénzmozgás pillanata: pontosan az a mező, amire a
                // rekonciliáció ablakoz.
                'created' => $providerMoment->getTimestamp(),
            ],
        ],
    ])]);

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // A mi óránk egy nappal későbbi.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:03:00Z'));

    app(Payments::class)->payDocument($this->documentId, $this->method->id);

    expect(DB::table('payments')->value('settled_at'))->toContain('2026-03-31');

    // És ezért a MÁRCIUSI ablakban jelenik meg, ahol a szolgáltató is.
    $march = $this->movements->between(
        Carbon::parse('2026-03-01T00:00:00Z'),
        Carbon::parse('2026-04-01T00:00:00Z'),
        $this->huf,
    );

    expect($march)->toHaveCount(1)
        ->and($march[0]->gatewayReference)->toBe('pi_kesei');
});

it('a vita a szolgáltató megnyitási idejével kerül be', function () {
    $payment = app(Payments::class)->payDocument($this->documentId, $this->method->id);

    app(Payments::class)->openDispute(
        $payment->id,
        'dp_kesei',
        DisputeState::NeedsResponse,
        Money::of(31_000, $this->huf),
        DisputeReason::Fraudulent,
        openedAt: Carbon::parse('2026-03-28T23:58:00Z'),
    );

    expect(DB::table('disputes')->value('provider_opened_at'))->toContain('2026-03-28');
});

it('a megnyert vita a SZOLGÁLTATÓ feloldási pillanata nélkül nem mozgás', function () {
    // Egy magabiztos rossz dátum két hamis tételt ad két hónapban; egy
    // nyilvánvalóan hiányos sor nem ad egyet sem.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $this->payments->openDispute(
        $payment->id,
        'dp_1',
        DisputeState::NeedsResponse,
        Money::of(31_000, $this->huf),
        DisputeReason::Fraudulent,
        openedAt: Carbon::parse('2026-03-10T10:00:00Z'),
    );

    $this->payments->advanceDispute((string) DB::table('disputes')->value('id'), DisputeState::Won);

    $movements = $this->movements->between(
        Carbon::parse('2026-01-01T00:00:00Z'),
        Carbon::parse('2026-12-01T00:00:00Z'),
        $this->huf,
    );

    expect(array_filter($movements, fn ($m): bool => $m->type === BalanceTransactionType::DisputeReversal))
        ->toBe([]);
});

it('a szolgáltatói megnyitási pillanat nélkül a vita sem mozgás', function () {
    // A megnyitás az a láb, ami MINDIG létezik — minden vitának van, csak a
    // megnyerteknek van visszafordítása. Kevert oszlopon ez lett volna a
    // gyakoribb hiba.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $this->payments->openDispute(
        $payment->id,
        'dp_datum_nelkul',
        DisputeState::NeedsResponse,
        Money::of(31_000, $this->huf),
        DisputeReason::Fraudulent,
    );

    $movements = $this->movements->between(
        Carbon::parse('2026-01-01T00:00:00Z'),
        Carbon::parse('2026-12-01T00:00:00Z'),
        $this->huf,
    );

    expect(array_filter($movements, fn ($m): bool => $m->type === BalanceTransactionType::Dispute))
        ->toBe([]);
});

it('a visszatérítés a SZOLGÁLTATÓ óráján van datálva, nem a miénken', function () {
    // A négy pillanat közül az utolsó — és az egyetlen, aminek az útja MA él.
    // A `refund.updated` webhook sorban áll, újrapróbálódik, néha a
    // holtlevélből játszódik újra: egy 23:58Z-re időbélyegzett visszatérítés,
    // amit egy héttel később írunk le, márciusban hiányzó esemény, áprilisban
    // ismeretlen tranzakció.
    $providerMoment = Carbon::parse('2026-03-31T23:58:00Z');
    $ourClock = Carbon::parse('2026-04-05T09:00:00Z');

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // EGY closure: a `Http::fake` hívások gyűlnek, az első illeszkedő nyer.
    Http::fake(function ($request) use ($providerMoment) {
        $url = $request->url();

        if (str_contains($url, '/payment_intents')) {
            return Http::response([
                'id' => 'pi_1', 'object' => 'payment_intent', 'amount' => 3_100_000,
                'currency' => 'huf', 'status' => 'succeeded', 'livemode' => false,
            ]);
        }

        if ($request->method() === 'POST') {
            // A létrehozó válasz `pending`: a kimenetel a visszakérdezésnél dől el.
            return Http::response([
                'id' => 're_1', 'object' => 'refund', 'amount' => 1_000_000,
                'currency' => 'huf', 'status' => 'pending',
            ]);
        }

        return Http::response(['object' => 'list', 'data' => [[
            'id' => 're_1',
            'object' => 'refund',
            'amount' => 1_000_000,
            'currency' => 'huf',
            'status' => 'succeeded',
            'metadata' => ['ventpay_refund_id' => (string) DB::table('refunds')->value('idempotency_key')],
            'balance_transaction' => ['id' => 'txn_1', 'created' => $providerMoment->getTimestamp()],
        ]]]);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $refund = $this->payments->refund($payment->id, Money::of(10_000, $this->huf), 'requested_by_customer', 't-1');

    expect(DB::table('refunds')->value('state'))->toBe('processing');

    // A mi óránk egy héttel későbbi — és a visszakérdezés most old fel.
    Carbon::setTestNow($ourClock);
    app(Payments::class)->syncFromProvider('re_1', GatewayObjectKind::Refund);

    expect(DB::table('refunds')->where('id', $refund->id)->value('refunded_at'))->toContain('2026-03-31');

    // Ezért a MÁRCIUSI ablakban jelenik meg, ahol a szolgáltató is.
    $march = $this->movements->between(
        Carbon::parse('2026-03-01T00:00:00Z'),
        Carbon::parse('2026-04-01T00:00:00Z'),
        $this->huf,
    );

    $refunds = array_values(array_filter($march, fn ($m): bool => $m->type === BalanceTransactionType::Refund));

    expect($refunds)->toHaveCount(1)
        ->and($refunds[0]->amount->amountMinor)->toBe(-10_000);
});

it('a visszajött visszatérítés KÉT mozgás, két napon — a kimenő nem tűnik el (HUMAN-QUEUE #37)', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $refund = $this->payments->refund($payment->id, Money::of(10_000, $this->huf), 'requested_by_customer', 'ticket-1');

    // Egy kiment visszatérítés, ami később elbukott: a sor úgy, ahogy a
    // Payments a szolgáltató válasza után rögzíti.
    DB::table('refunds')->where('id', $refund->id)->update([
        'state' => 'failed',
        'gateway_reference' => DB::raw("coalesce(gateway_reference, 're_teszt')"),
        'refunded_at' => Carbon::parse('2026-04-02T10:00:00Z'),
        'reversed_at' => Carbon::parse('2026-04-20T10:00:00Z'),
    ]);

    $movements = $this->movements->between($this->from, $this->until, $this->huf);
    $types = array_map(fn ($m): string => $m->type->value, $movements);
    $total = array_sum(array_map(fn ($m): int => $m->amount->amountMinor, $movements));

    expect($types)->toEqualCanonicalizing(['charge', 'refund', 'refund_reversal'])
        // 31 000 be, 10 000 ki, 10 000 vissza.
        ->and($total)->toBe(31_000);

    // Az ablakok külön: a visszatérítés áprilisban kiment, a visszajövetel
    // egy olyan ablakban is önállóan látszik, ami a kimenőt már nem fedi.
    $late = $this->movements->between(Carbon::parse('2026-04-15T00:00:00Z'), $this->until, $this->huf);

    expect(array_map(fn ($m): string => $m->type->value, $late))->toBe(['refund_reversal']);
});
