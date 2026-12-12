<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * The Null driver is what the whole system runs on with zero credentials
 * (CLAUDE.md 6.), so its Connect money behaves like a provider's in the one
 * way that matters: what it was not asked on THIS account it does not know.
 * A read-back for another account is "no answer", never someone else's
 * object.
 */

beforeEach(function () {
    $tenant = Tenant::create(['slug' => 'null-money', 'name' => 'Null Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($tenant->id, Mode::Test);
    $this->null = app(NullGateway::class);
    $this->huf = new Currency('HUF', 0);
});

afterEach(fn () => app(TenantContext::class)->forget());

function null_unanswered(Closure $read): void
{
    expect($read)->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable));
}

it('a terhelés, a visszatérítés és a hosztolt oldal csak a saját fiókján olvasható vissza', function () {
    $intent = $this->null->chargeMerchantOffSession(new MerchantChargeRequest(
        'acct_1NullAlpha0001', (string) Str::uuid(), Money::of(30_000, $this->huf), Money::zero($this->huf), 'cus_Guest0001', 'pm_1Card0001', 'null-charge',
    ));
    $refund = $this->null->refundMerchantPayment(new MerchantRefundRequest(
        'acct_1NullAlpha0001', $intent->reference, (string) Str::uuid(), Money::of(1_000, $this->huf), false, null, 'null-refund',
    ));
    $checkout = $this->null->createMerchantCheckout(new MerchantCheckoutRequest(
        'acct_1NullAlpha0001', (string) Str::uuid(), Money::of(30_000, $this->huf), Money::zero($this->huf), 'Szalon',
        'https://ok.test', 'https://no.test', false, null, null, 'null-checkout',
    ));

    expect($this->null->retrieveMerchantIntent('acct_1NullAlpha0001', $intent->reference)->state)->toBe(MerchantIntentState::Succeeded)
        ->and($this->null->retrieveMerchantRefund('acct_1NullAlpha0001', $refund->reference)->status)->toBe(MerchantRefundStatus::Succeeded)
        ->and($this->null->retrieveMerchantCheckout('acct_1NullAlpha0001', $checkout->reference)->reference)->toBe($checkout->reference);

    null_unanswered(fn () => $this->null->retrieveMerchantIntent('acct_1NullOther0001', $intent->reference));
    null_unanswered(fn () => $this->null->retrieveMerchantRefund('acct_1NullOther0001', $refund->reference));
    null_unanswered(fn () => $this->null->retrieveMerchantRefund('acct_1NullAlpha0001', 'null_mre_never'));
    null_unanswered(fn () => $this->null->retrieveMerchantCheckout('acct_1NullOther0001', $checkout->reference));
});

it('a lemondott szándék lemondottként olvasható vissza; más fiókról a lemondás semmit nem változtat', function () {
    $intent = $this->null->chargeMerchantOffSession(new MerchantChargeRequest(
        'acct_1NullAlpha0001', (string) Str::uuid(), Money::of(30_000, $this->huf), Money::zero($this->huf), 'cus_Guest0001', 'pm_1Card0001', 'null-cancel',
    ));

    $this->null->cancelMerchantIntent('acct_1NullOther0001', $intent->reference, 'k-other');
    expect($this->null->retrieveMerchantIntent('acct_1NullAlpha0001', $intent->reference)->state)->toBe(MerchantIntentState::Succeeded);

    $this->null->cancelMerchantIntent('acct_1NullAlpha0001', $intent->reference, 'k-own');
    expect($this->null->retrieveMerchantIntent('acct_1NullAlpha0001', $intent->reference)->state)->toBe(MerchantIntentState::Canceled);
});
