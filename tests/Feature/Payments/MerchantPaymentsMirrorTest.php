<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\DisputeReasonCode;
use App\Modules\Payments\Domain\MerchantPayment\ForbiddenMerchantTransition;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentFailureCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotRefundable;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantReferenceReused;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundExceedsPayment;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeExceedsCharge;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Payments\Domain\MerchantPayment\RefundOrigin;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A merchant-forgalom tükre (ADR 0012 V2b): a szolgáltató visszakérdezett
 * állapotát követi, a platformdíjat egy kerekítéssel számolja, a visszatérített
 * díjat largest remainderrel osztja, és a főkönyvbe SEMMIT nem ír.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'salon', 'name' => 'Salon Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->huf = new Currency('HUF', 0);

    [$this->merchant, $this->customer] = mirror_parents();
    $this->payments = app(MerchantPayments::class);
});

/**
 * @return array{0: string, 1: string}
 */
function mirror_parents(): array
{
    $tenantId = app(TenantContext::class)->id();
    $merchant = (string) Str::uuid();
    $customer = (string) Str::uuid();

    DB::table('merchants')->insert([
        'id' => $merchant, 'tenant_id' => $tenantId, 'external_ref' => 'vemoa:m-'.Str::random(6), 'display_name' => 'Szalon',
        'country' => 'HU', 'currency' => 'HUF', 'business_category' => 'hair_salon', 'status' => 'active',
        'charges_enabled' => true, 'payouts_enabled' => true, 'requirements' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $tenantId, 'name' => 'Vendég', 'created_at' => now(), 'updated_at' => now()]);

    return [$merchant, $customer];
}

function mirror_payment(int $amount = 30_000, ?PlatformFeeSchedule $fee = null, ?string $intent = null): string
{
    $huf = new Currency('HUF', 0);

    return app(MerchantPayments::class)->record(new MerchantPaymentDraft(
        merchantId: test()->merchant,
        customerId: test()->customer,
        purpose: MerchantPaymentPurpose::Deposit,
        amount: Money::of($amount, $huf),
        feeSchedule: $fee ?? PlatformFeeSchedule::none($huf),
        provider: 'null',
        intentReference: $intent ?? 'null_pi_'.Str::random(10),
    ));
}

function mirror_succeeded(int $amount = 30_000, ?PlatformFeeSchedule $fee = null): string
{
    $id = mirror_payment($amount, $fee);
    app(MerchantPayments::class)->moveTo($id, MerchantPaymentStatus::Succeeded);

    return $id;
}

function mirror_refund(string $paymentId, int $amount, ?string $reference = null, MerchantRefundStatus $status = MerchantRefundStatus::Succeeded): string
{
    return app(MerchantPayments::class)->recordRefund($paymentId, new MerchantRefundDraft(
        amount: Money::of($amount, new Currency('HUF', 0)),
        origin: RefundOrigin::Api,
        status: $status,
        providerReference: $reference ?? 'null_re_'.Str::random(10),
    ));
}

it('rögzíti a fizetést a tenant díjbeállításával, egy kerekítéssel lefelé, és auditál', function () {
    $id = mirror_payment(10_039, PlatformFeeSchedule::of(250, Money::zero($this->huf)));

    $payment = $this->payments->find($id);

    expect($payment->status)->toBe(MerchantPaymentStatus::RequiresPaymentMethod)
        ->and($payment->amount->amountMinor)->toBe(10_039)
        ->and($payment->platformFee->amountMinor)->toBe(250)
        ->and($payment->amountRefunded->isZero())->toBeTrue()
        ->and($payment->disputed)->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'merchant_payment.recorded')->where('resource_id', $id)->count())->toBe(1);
});

it('a terhelésnél nem kisebb díj elutasítva, és semmi nem íródik', function () {
    expect(fn () => mirror_payment(500, PlatformFeeSchedule::of(0, Money::of(500, $this->huf))))
        ->toThrow(PlatformFeeExceedsCharge::class);

    expect(DB::table('merchant_payments')->count())->toBe(0);
});

it('az állapotgép: a sikeres fizetés idővel rögzül, a hibakód a sikertelenre kerül, tiltott átmenet hiba', function () {
    $ok = mirror_succeeded();
    expect($this->payments->find($ok)->succeededAt)->not->toBeNull();

    $failed = mirror_payment();
    $this->payments->moveTo($failed, MerchantPaymentStatus::Failed, MerchantPaymentFailureCode::InsufficientFunds);
    expect($this->payments->find($failed)->failureCode)->toBe(MerchantPaymentFailureCode::InsufficientFunds);

    expect(fn () => $this->payments->moveTo($ok, MerchantPaymentStatus::Failed))->toThrow(ForbiddenMerchantTransition::class)
        ->and(fn () => $this->payments->moveTo($ok, MerchantPaymentStatus::Refunded))->toThrow(ForbiddenMerchantTransition::class)
        ->and(fn () => $this->payments->moveTo($ok, MerchantPaymentStatus::Succeeded))->not->toThrow(Throwable::class);
});

it('három részleges visszatérítés: a díjrészek 33 + 34 + 33 = 100, az állapot részlegesből teljes', function () {
    $id = mirror_succeeded(30_000, PlatformFeeSchedule::of(0, Money::of(100, $this->huf)));

    mirror_refund($id, 10_000);
    expect($this->payments->find($id)->status)->toBe(MerchantPaymentStatus::PartiallyRefunded);

    mirror_refund($id, 10_000);
    mirror_refund($id, 10_000);

    $payment = $this->payments->find($id);

    expect($payment->status)->toBe(MerchantPaymentStatus::Refunded)
        ->and($payment->amountRefunded->amountMinor)->toBe(30_000)
        ->and($payment->platformFeeRefunded->amountMinor)->toBe(100)
        ->and(DB::table('merchant_refunds')->orderBy('created_at')->orderBy('id')->pluck('platform_fee_refunded_minor')->map(fn ($v): int => (int) $v)->sort()->values()->all())
        ->toBe([33, 33, 34]);
});

it('a terhelésnél több nem téríthető vissza; nem beérkezett pénz sem', function () {
    $id = mirror_succeeded(1_000);
    mirror_refund($id, 600);

    expect(fn () => mirror_refund($id, 401))->toThrow(MerchantRefundExceedsPayment::class)
        ->and(fn () => mirror_refund(mirror_payment(), 1))->toThrow(MerchantPaymentNotRefundable::class);

    expect(DB::table('merchant_refunds')->count())->toBe(1);
});

it('ugyanaz a szolgáltatói visszatérítés kétszer: egy sor (a webhook többször jöhet); másik fizetésen ugyanaz a hivatkozás hiba', function () {
    $id = mirror_succeeded(1_000);

    $first = mirror_refund($id, 300, 'null_re_same0001');
    $again = mirror_refund($id, 300, 'null_re_same0001');

    expect($again)->toBe($first)
        ->and(DB::table('merchant_refunds')->count())->toBe(1)
        ->and($this->payments->find($id)->amountRefunded->amountMinor)->toBe(300);

    $other = mirror_succeeded(1_000);
    expect(fn () => mirror_refund($other, 300, 'null_re_same0001'))->toThrow(MerchantReferenceReused::class)
        ->and(fn () => mirror_refund($id, 299, 'null_re_same0001'))->toThrow(MerchantReferenceReused::class);
});

it('a visszajött (failed) visszatérítés visszanyitja a fizetést, és a díjrészét is visszaveszi', function () {
    $id = mirror_succeeded(1_000, PlatformFeeSchedule::of(0, Money::of(10, $this->huf)));
    $refund = mirror_refund($id, 1_000);

    expect($this->payments->find($id)->status)->toBe(MerchantPaymentStatus::Refunded);

    $this->payments->moveRefundTo($refund, MerchantRefundStatus::Failed);

    $payment = $this->payments->find($id);
    expect($payment->status)->toBe(MerchantPaymentStatus::Succeeded)
        ->and($payment->amountRefunded->isZero())->toBeTrue()
        ->and($payment->platformFeeRefunded->isZero())->toBeTrue()
        ->and(fn () => $this->payments->moveRefundTo($refund, MerchantRefundStatus::Succeeded))->toThrow(ForbiddenMerchantTransition::class);
});

it('a vita: rögzül, hivatkozás szerint frissül, elveszítve lezárul; tiltott átmenet hiba', function () {
    $id = mirror_succeeded(12_700);
    $draft = fn (MerchantDisputeStatus $status): MerchantDisputeDraft => new MerchantDisputeDraft(
        amount: Money::of(12_700, $this->huf),
        reason: DisputeReasonCode::Fraudulent,
        status: $status,
        providerReference: 'null_dp_0000001',
    );

    $dispute = $this->payments->recordDispute($id, $draft(MerchantDisputeStatus::NeedsResponse));
    expect($this->payments->find($id)->disputed)->toBeTrue();

    expect($this->payments->recordDispute($id, $draft(MerchantDisputeStatus::Lost)))->toBe($dispute);
    expect(DB::table('merchant_disputes')->where('id', $dispute)->value('closed_at'))->not->toBeNull()
        ->and(DB::table('merchant_disputes')->count())->toBe(1)
        ->and(fn () => $this->payments->recordDispute($id, $draft(MerchantDisputeStatus::Won)))->toThrow(ForbiddenMerchantTransition::class);
});

it('fizetés, visszatérítés és elvesztett vita után a főkönyv ÉRINTETLEN, és a kimenő eseménysorba sem kerül főkönyvi esemény (ADR 0012 6.)', function () {
    $entries = DB::table('journal_entries')->count();
    $outbox = DB::table('outbox_events')->count();

    $id = mirror_succeeded(12_700, PlatformFeeSchedule::of(0, Money::of(100, $this->huf)));
    mirror_refund($id, 2_700);
    $this->payments->recordDispute($id, new MerchantDisputeDraft(
        amount: Money::of(10_000, $this->huf), reason: DisputeReasonCode::Fraudulent,
        status: MerchantDisputeStatus::Lost, providerReference: 'null_dp_0000002',
    ));

    expect(DB::table('journal_entries')->count())->toBe($entries)
        ->and(DB::table('journal_lines')->count())->toBe(0)
        // V4b/V4c: the outbound events are the consumer's own (ADR 0012 13.) —
        // the refund, the dispute and its close — and nothing of the ledger's.
        ->and(DB::table('outbox_events')->skip($outbox)->take(PHP_INT_MAX)->orderBy('sequence')->pluck('name')->all())
        ->toBe(['merchant_payment.refunded', 'merchant_payment.disputed', 'merchant_dispute.closed']);
});

it('az éles világban CONNECT_LIVE nélkül futásidőben 409 connect-not-live, és semmi nem íródik', function () {
    $this->context->bind($this->tenant->id, Mode::Live);
    [$this->merchant, $this->customer] = mirror_parents();

    expect(fn () => mirror_payment())->toThrow(ConnectNotLive::class)
        ->and(DB::table('merchant_payments')->count())->toBe(0);
});

it('a teszt világ sora nem mutathat élő merchantra — az összetett kulcs akkor is fog, ha az RLS nem', function () {
    $this->context->bind($this->tenant->id, Mode::Live);
    [$liveMerchant] = mirror_parents();
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(fn () => DB::table('merchant_payments')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'merchant_id' => $liveMerchant, 'customer_id' => $this->customer,
        'purpose' => 'deposit', 'status' => 'processing', 'currency' => 'HUF', 'amount_minor' => 1_000, 'provider' => 'null',
        'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('az adatbázis is őrzi a pénz-invariánsokat: díj < összeg, visszatérített ≤ összeg, nincs nulla vagy negatív összeg', function (array $override) {
    expect(fn () => DB::table('merchant_payments')->insert(array_merge([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'merchant_id' => $this->merchant, 'customer_id' => $this->customer,
        'purpose' => 'deposit', 'status' => 'processing', 'currency' => 'HUF', 'amount_minor' => 1_000, 'provider' => 'null',
        'created_at' => now(), 'updated_at' => now(),
    ], $override)))->toThrow(QueryException::class);
})->with([
    'díj = összeg' => [['platform_fee_minor' => 1_000]],
    'visszatérített > összeg' => [['amount_refunded_minor' => 1_001]],
    'nulla összeg' => [['amount_minor' => 0]],
    'ismeretlen állapot' => [['status' => 'paid']],
    'ismeretlen cél' => [['purpose' => 'tip']],
]);

it('másik bérlő a tükröt nem látja', function () {
    $id = mirror_succeeded();

    $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($other->id, Mode::Test);

    expect(app(MerchantPayments::class)->find($id))->toBeNull()
        ->and(DB::table('merchant_payments')->count())->toBe(0);
});

it('részleges visszatérítés visszajön, utána újabbak a teljes összegig: a díjrészek összege BITRE a díj', function () {
    $id = mirror_succeeded(30_000, PlatformFeeSchedule::of(0, Money::of(100, $this->huf)));

    $bounced = mirror_refund($id, 10_000);
    $this->payments->moveRefundTo($bounced, MerchantRefundStatus::Failed);

    mirror_refund($id, 7_000);
    mirror_refund($id, 23_000);

    $payment = $this->payments->find($id);

    expect($payment->status)->toBe(MerchantPaymentStatus::Refunded)
        ->and($payment->amountRefunded->amountMinor)->toBe(30_000)
        ->and($payment->platformFeeRefunded->amountMinor)->toBe(100);
});

it('a szolgáltató által újraküldött visszatérítés állapota továbblép (pending → succeeded), új sor nélkül', function () {
    $id = mirror_succeeded(1_000);
    $refund = mirror_refund($id, 400, 'null_re_pending01', MerchantRefundStatus::Pending);

    expect(mirror_refund($id, 400, 'null_re_pending01', MerchantRefundStatus::Succeeded))->toBe($refund)
        ->and(DB::table('merchant_refunds')->where('id', $refund)->value('status'))->toBe('succeeded')
        ->and(DB::table('merchant_refunds')->count())->toBe(1);
});

it('a már sikeres visszatérítésre egy későbbi „canceled" nem írhat (a párhuzamos esetet a zár alatti újraolvasás fedi, itt nem mérjük)', function () {
    $id = mirror_succeeded(1_000);
    $refund = mirror_refund($id, 400, 'null_re_stale0001', MerchantRefundStatus::Pending);
    mirror_refund($id, 400, 'null_re_stale0001', MerchantRefundStatus::Succeeded);

    expect(fn () => $this->payments->moveRefundTo($refund, MerchantRefundStatus::Canceled))->toThrow(ForbiddenMerchantTransition::class)
        ->and($this->payments->find($id)->amountRefunded->amountMinor)->toBe(400);
});

it('a ventPay által indított visszatérítés a szolgáltatói hívás ELŐTT rögzül (pending, hivatkozás nélkül), a plafon előre ellenőrzött, a visszakérdezés megtalálja', function () {
    $id = mirror_succeeded(1_000, PlatformFeeSchedule::of(0, Money::of(10, $this->huf)));

    $refund = $this->payments->openRefund($id, Money::of(600, $this->huf));

    expect(DB::table('merchant_refunds')->where('id', $refund)->value('provider_reference'))->toBeNull()
        ->and(DB::table('merchant_refunds')->where('id', $refund)->value('status'))->toBe('pending')
        ->and($this->payments->find($id)->amountRefunded->amountMinor)->toBe(600)
        ->and(fn () => $this->payments->openRefund($id, Money::of(401, $this->huf)))->toThrow(MerchantRefundExceedsPayment::class);

    $this->payments->attachRefundReference($refund, 'null_re_opened001');
    $this->payments->attachRefundReference($refund, 'null_re_opened001');

    expect(fn () => $this->payments->attachRefundReference($refund, 'null_re_other0001'))->toThrow(MerchantReferenceReused::class);

    expect($this->payments->recordRefund($id, new MerchantRefundDraft(
        amount: Money::of(600, $this->huf), origin: RefundOrigin::Api,
        status: MerchantRefundStatus::Succeeded, providerReference: 'null_re_opened001',
    )))->toBe($refund);
});

it('a már sikertelenként érkező visszatérítés szolgáltatói tény: rögzül plafon-ellenőrzés és díjrész nélkül', function () {
    $id = mirror_succeeded(1_000, PlatformFeeSchedule::of(0, Money::of(10, $this->huf)));
    mirror_refund($id, 1_000);

    $failed = mirror_refund($id, 1_000, 'null_re_failed001', MerchantRefundStatus::Failed);

    expect(DB::table('merchant_refunds')->where('id', $failed)->value('platform_fee_refunded_minor'))->toBe(0)
        ->and($this->payments->find($id)->amountRefunded->amountMinor)->toBe(1_000);
});

it('a visszatérített fizetésre újraküldött „succeeded" visszakérdezés no-op, nem hiba', function () {
    $id = mirror_succeeded(1_000);
    mirror_refund($id, 1_000);

    $this->payments->moveTo($id, MerchantPaymentStatus::Succeeded);

    expect($this->payments->find($id)->status)->toBe(MerchantPaymentStatus::Refunded);
});

it('a vita összegének és okának változása is az auditba kerül', function () {
    $id = mirror_succeeded(12_700);
    $draft = fn (int $amount, DisputeReasonCode $reason): MerchantDisputeDraft => new MerchantDisputeDraft(
        amount: Money::of($amount, $this->huf), reason: $reason,
        status: MerchantDisputeStatus::NeedsResponse, providerReference: 'null_dp_changed01',
    );

    $dispute = $this->payments->recordDispute($id, $draft(12_700, DisputeReasonCode::Fraudulent));
    $this->payments->recordDispute($id, $draft(5_000, DisputeReasonCode::NotReceived));
    $this->payments->recordDispute($id, $draft(5_000, DisputeReasonCode::NotReceived));

    $changes = DB::table('audit_logs')->where('action', 'merchant_dispute.changed')->where('resource_id', $dispute)->pluck('changes');

    expect($changes)->toHaveCount(1)
        ->and((string) $changes[0])->toContain('12700')->toContain('not_received');
});

it('egy másik fizetés szolgáltatói hivatkozása nem vehető fel: MerchantReferenceReused, nem 500', function () {
    mirror_payment(intent: 'null_pi_shared0001');

    expect(fn () => mirror_payment(intent: 'null_pi_shared0001'))->toThrow(MerchantReferenceReused::class);
});

it('a fizetés csak a SAJÁT merchantja és vendége kártyáját terhelheti, és a kártya mandátuma is az övék (ADR 0012 14. (a))', function () {
    $tenantId = $this->tenant->id;
    $otherGuest = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $otherGuest, 'tenant_id' => $tenantId, 'name' => 'Másik vendég', 'created_at' => now(), 'updated_at' => now()]);

    $mandate = (string) Str::uuid();
    DB::table('merchant_mandates')->insert([
        'id' => $mandate, 'tenant_id' => $tenantId, 'merchant_id' => $this->merchant, 'customer_id' => $otherGuest,
        'text_version' => 'v1', 'text' => 'Hozzájárulok.', 'purposes' => '["pass"]', 'max_amount_minor' => 5_000,
        'currency' => 'HUF', 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $card = [
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'merchant_id' => $this->merchant, 'mandate_id' => $mandate,
        'scope' => 'merchant', 'type' => 'card', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030,
        'provider_reference' => 'null_pm_'.Str::random(10), 'created_at' => now(), 'updated_at' => now(),
    ];

    // A mandátum a MÁSIK vendégé: ehhez a vendéghez nem köthető kártya.
    expect(fn () => DB::transaction(fn () => DB::table('merchant_payment_methods')->insert($card + ['customer_id' => $this->customer])))->toThrow(QueryException::class);

    DB::table('merchant_payment_methods')->insert($card + ['customer_id' => $otherGuest]);

    // A kártya a másik vendégé: ennek a vendégnek a fizetése nem terhelheti.
    expect(fn () => mirror_payment_with_card($card['id']))->toThrow(QueryException::class);
});

function mirror_payment_with_card(string $cardId): string
{
    return app(MerchantPayments::class)->record(new MerchantPaymentDraft(
        merchantId: test()->merchant,
        customerId: test()->customer,
        purpose: MerchantPaymentPurpose::Pass,
        amount: Money::of(1_000, new Currency('HUF', 0)),
        feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)),
        provider: 'null',
        offSession: true,
        paymentMethodId: $cardId,
    ));
}

it('az éles világban CONNECT_LIVE nélkül MINDEN írás 409 — állapotváltás, visszatérítés, vita is', function () {
    $this->context->bind($this->tenant->id, Mode::Live);
    [$this->merchant, $this->customer] = mirror_parents();

    config()->set('ventpay.live.connect', true);
    $id = mirror_succeeded(1_000);
    $refund = mirror_refund($id, 100, 'null_re_live00001', MerchantRefundStatus::Pending);
    config()->set('ventpay.live.connect', false);

    $dispute = new MerchantDisputeDraft(
        amount: Money::of(1_000, $this->huf), reason: DisputeReasonCode::Other,
        status: MerchantDisputeStatus::NeedsResponse, providerReference: 'null_dp_live00001',
    );

    expect(fn () => $this->payments->moveTo($id, MerchantPaymentStatus::Succeeded))->toThrow(ConnectNotLive::class)
        ->and(fn () => mirror_refund($id, 100))->toThrow(ConnectNotLive::class)
        ->and(fn () => $this->payments->openRefund($id, Money::of(100, $this->huf)))->toThrow(ConnectNotLive::class)
        ->and(fn () => $this->payments->attachRefundReference($refund, 'null_re_live00002'))->toThrow(ConnectNotLive::class)
        ->and(fn () => $this->payments->moveRefundTo($refund, MerchantRefundStatus::Succeeded))->toThrow(ConnectNotLive::class)
        ->and(fn () => $this->payments->recordDispute($id, $dispute))->toThrow(ConnectNotLive::class);

    expect(DB::table('merchant_refunds')->count())->toBe(1)
        ->and(DB::table('merchant_disputes')->count())->toBe(0);
});

it('ha a ventPay által nyitott visszatérítés hivatkozása nem került fel, a visszakérdezés ÁTVESZI a sort — nincs dupla számolás', function () {
    $id = mirror_succeeded(1_000, PlatformFeeSchedule::of(0, Money::of(10, $this->huf)));
    $opened = $this->payments->openRefund($id, Money::of(600, $this->huf));
    // Only a row whose provider call left can be adopted (V4b review N1).
    $this->payments->markRefundSent($opened);

    $adopted = mirror_refund($id, 600, 'null_re_readback01', MerchantRefundStatus::Succeeded);

    expect($adopted)->toBe($opened)
        ->and(DB::table('merchant_refunds')->count())->toBe(1)
        ->and(DB::table('merchant_refunds')->where('id', $opened)->value('status'))->toBe('succeeded')
        ->and(DB::table('merchant_refunds')->where('id', $opened)->value('provider_reference'))->toBe('null_re_readback01')
        ->and($this->payments->find($id)->amountRefunded->amountMinor)->toBe(600)
        ->and(DB::table('audit_logs')->where('action', 'merchant_refund.reference_attached')->where('resource_id', $opened)->exists())->toBeTrue();

    // A késve érkező attach ugyanazzal a hivatkozással no-op, mással ütközés.
    $this->payments->attachRefundReference($opened, 'null_re_readback01');
    expect(fn () => $this->payments->attachRefundReference($opened, 'null_re_readback02'))->toThrow(MerchantReferenceReused::class);
});

it('más összegű szolgáltatói visszatérítés nem veszi át a nyitott sort', function () {
    $id = mirror_succeeded(1_000);
    $opened = $this->payments->openRefund($id, Money::of(600, $this->huf));

    $other = mirror_refund($id, 300, 'null_re_dashboard1', MerchantRefundStatus::Succeeded);

    expect($other)->not->toBe($opened)
        ->and($this->payments->find($id)->amountRefunded->amountMinor)->toBe(900);
});

it('a fizetés sikere előtt érkező, már sikertelen visszatérítés csak az összegeket érinti, a fizetés állapotgépét nem', function () {
    $id = mirror_payment();
    $this->payments->moveTo($id, MerchantPaymentStatus::Processing);

    mirror_refund($id, 100, 'null_re_early00001', MerchantRefundStatus::Failed);

    expect($this->payments->find($id)->status)->toBe(MerchantPaymentStatus::Processing);
});

it('szolgáltatói eredetű visszatérítés hivatkozás nélkül nem létezhet (DB CHECK)', function () {
    $id = mirror_succeeded(1_000);
    $refund = $this->payments->openRefund($id, Money::of(100, $this->huf));

    expect(fn () => DB::transaction(fn () => DB::table('merchant_refunds')->where('id', $refund)->update(['origin' => 'provider'])))
        ->toThrow(QueryException::class);
});

// ── Connect V4b: the off-session charge in the mirror ────────────────────

function mirror_off_session(string $account = 'acct_1MirrorAlpha0001'): string
{
    return app(MerchantPayments::class)->record(new MerchantPaymentDraft(
        merchantId: test()->merchant,
        customerId: test()->customer,
        purpose: MerchantPaymentPurpose::Balance,
        amount: Money::of(30_000, new Currency('HUF', 0)),
        feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)),
        provider: 'null',
        offSession: true,
        initialStatus: MerchantPaymentStatus::Processing,
        accountReference: $account,
    ));
}

function mirror_read(string $reference, MerchantIntentState $state, string $account = 'acct_1MirrorAlpha0001', int $amount = 30_000): MerchantIntentReadback
{
    return new MerchantIntentReadback($reference, $account, false, $state, Money::of($amount, new Currency('HUF', 0)),
        $state === MerchantIntentState::Succeeded ? 'ch_'.$reference : null, null);
}

it('V4b: a processing születés csak nevesített fiókú off-session terhelésé', function () {
    expect(fn () => app(MerchantPayments::class)->record(new MerchantPaymentDraft(
        merchantId: test()->merchant, customerId: test()->customer, purpose: MerchantPaymentPurpose::Balance,
        amount: Money::of(1_000, $this->huf), feeSchedule: PlatformFeeSchedule::none($this->huf), provider: 'null',
        offSession: true, initialStatus: MerchantPaymentStatus::Processing,
    )))->toThrow(InvalidArgumentException::class);
});

it('V4b: a szándék csatolása idempotens; másik szándék vagy másik fiók ütközés, nem felülírás', function () {
    $id = mirror_off_session();

    $this->payments->attachIntent($id, 'pi_3MirrorOne0001', 'acct_1MirrorAlpha0001');
    $this->payments->attachIntent($id, 'pi_3MirrorOne0001', 'acct_1MirrorAlpha0001');

    expect(fn () => $this->payments->attachIntent($id, 'pi_3MirrorTwo0001', 'acct_1MirrorAlpha0001'))->toThrow(MerchantReferenceReused::class)
        ->and(fn () => $this->payments->attachIntent(mirror_off_session(), 'pi_3MirrorThree001', 'acct_1MirrorOther0001'))->toThrow(MerchantReferenceReused::class)
        ->and(DB::table('merchant_payments')->where('id', $id)->value('intent_reference'))->toBe('pi_3MirrorOne0001');
});

it('V4b: a visszakérdezett szándék állapota: lemondott → canceled; más szándék ütközés; visszafelé nem lép', function () {
    $canceled = mirror_off_session();
    $this->payments->attachIntent($canceled, 'pi_3MirrorCancel01', 'acct_1MirrorAlpha0001');
    $this->payments->settleIntent($canceled, mirror_read('pi_3MirrorCancel01', MerchantIntentState::Canceled));

    expect($this->payments->find($canceled)->status)->toBe(MerchantPaymentStatus::Canceled)
        ->and(fn () => $this->payments->settleIntent($canceled, mirror_read('pi_3MirrorElse0001', MerchantIntentState::Succeeded)))->toThrow(MerchantReferenceReused::class);

    $paid = mirror_off_session();
    $this->payments->attachIntent($paid, 'pi_3MirrorPaid0001', 'acct_1MirrorAlpha0001');
    $this->payments->settleIntent($paid, mirror_read('pi_3MirrorPaid0001', MerchantIntentState::Succeeded));
    $this->payments->settleIntent($paid, mirror_read('pi_3MirrorPaid0001', MerchantIntentState::Processing));

    expect($this->payments->find($paid)->status)->toBe(MerchantPaymentStatus::Succeeded);
});

it('V4b: az elutasítás idempotens, a sikeres fizetést nem utasítja el', function () {
    $refused = mirror_off_session();
    $this->payments->refuse($refused, MerchantPaymentFailureCode::CardDeclined);
    $this->payments->refuse($refused, MerchantPaymentFailureCode::CardDeclined);

    expect(DB::table('outbox_events')->where('name', 'merchant_payment.failed')->count())->toBe(1);

    $paid = mirror_off_session();
    $this->payments->attachIntent($paid, 'pi_3MirrorPaid0002', 'acct_1MirrorAlpha0001');
    $this->payments->settleIntent($paid, mirror_read('pi_3MirrorPaid0002', MerchantIntentState::Succeeded));

    expect(fn () => $this->payments->refuse($paid, MerchantPaymentFailureCode::CardDeclined))->toThrow(ForbiddenMerchantTransition::class);
});

it('V4b: a visszatérítések listája idegen azonosítóra üres', function () {
    expect($this->payments->refundsOf('not-a-uuid'))->toBe([])
        ->and($this->payments->refundsOf((string) Str::uuid()))->toBe([]);
});

it('V4b: a hosztolt oldal csatolása idempotens; másik oldal ütközés; az off-session fizetés oldala csak a saját fiókján nyílhat', function () {
    $id = mirror_off_session();
    $this->payments->attachCheckout($id, 'cs_test_Mirror0001', 'acct_1MirrorAlpha0001');
    $this->payments->attachCheckout($id, 'cs_test_Mirror0001', 'acct_1MirrorAlpha0001');

    expect(fn () => $this->payments->attachCheckout($id, 'cs_test_Mirror0002', 'acct_1MirrorAlpha0001'))->toThrow(MerchantReferenceReused::class)
        ->and(fn () => $this->payments->attachCheckout(mirror_off_session(), 'cs_test_Mirror0003', 'acct_1MirrorOther0001'))->toThrow(MerchantReferenceReused::class)
        ->and(DB::table('merchant_payments')->where('id', $id)->value('checkout_reference'))->toBe('cs_test_Mirror0001');
});
