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
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
    $this->context->bind($this->tenant->id);

    $this->huf = new Currency('HUF', 0);

    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(31_000, $this->huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customer = app(Customers::class)->create('Fizető Kft.')->id;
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

it('az elvesztett vita negatív mozgás, a RENDEZÉS napján', function () {
    // A dátum az, amikor a pénz mozdult, nem az, amikor a sort utoljára
    // írtuk. `updated_at`-ra kötve egy márciusban elvesztett vita, aminek a
    // sorát áprilisban bármi megérinti — egy ismételten kézbesített
    // `charge.dispute.closed`, bármilyen későbbi írás —, kiesne márciusból és
    // megjelenne áprilisban: ugyanarra a pénzre március hiányzó eseményt,
    // április ismeretlen tranzakciót adna, akár egy már lezárt hónapba.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $this->payments->openDispute(
        $payment->id,
        'dp_1',
        DisputeState::Lost,
        Money::of(31_000, $this->huf),
        'fraudulent',
    );

    DB::table('disputes')->update([
        'resolved_at' => '2026-04-10T10:00:00Z',
        // Sokkal később megérintve — ez a mező nem a mozgás ideje.
        'updated_at' => '2026-06-01T10:00:00Z',
    ]);

    $april = $this->movements->between(
        Carbon::parse('2026-04-01T00:00:00Z'),
        Carbon::parse('2026-05-01T00:00:00Z'),
        $this->huf,
    );

    $dispute = array_values(array_filter(
        $april,
        fn ($m): bool => $m->type === BalanceTransactionType::Dispute,
    ));

    expect($dispute)->toHaveCount(1)
        ->and($dispute[0]->gatewayReference)->toBe('dp_1')
        ->and($dispute[0]->amount->amountMinor)->toBe(-31_000);

    // És júniusban, ahova az `updated_at` tenné, nincs semmi.
    expect($this->movements->between(
        Carbon::parse('2026-06-01T00:00:00Z'),
        Carbon::parse('2026-07-01T00:00:00Z'),
        $this->huf,
    ))->toBe([]);
});

it('a rendezetlen vita nem mozgás — a pénzt visszatartják, de nem mozdítják', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $this->payments->openDispute(
        $payment->id,
        'dp_2',
        DisputeState::NeedsResponse,
        Money::of(31_000, $this->huf),
        'fraudulent',
    );

    $movements = $this->movements->between($this->from, $this->until, $this->huf);

    expect(array_filter($movements, fn ($m): bool => $m->type === BalanceTransactionType::Dispute))->toBe([]);
});
