<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\MerchantPayment\ChargedMerchantPayment;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantChargeStart;
use DateTimeInterface;

/**
 * Off-session charges to a guest's card saved at a merchant (Connect V4b, ADR
 * 0012 2., 12.3, 14. (a)), on the bound tenant and world.
 */
interface MerchantCharges
{
    /**
     * Every refusal comes before anything is written: `CONNECT_LIVE` in the
     * live world, a merchant that can take payments, the guest's own card at
     * THIS merchant (`UnknownMerchantReference`), a mandate in force
     * (`MandateRequired`) whose purposes and ceiling cover the charge
     * (`MandateExceeded`). A `requestKey` a payment already holds returns that
     * payment, without a provider call.
     *
     * Records the payment — `processing`, committed — and charges the card in
     * ONE provider call, keyed by the record (`merchant-payment:<id>:charge`). The issuer wanting the guest
     * is `requires_action` with ventPay's own link to a new hosted page on the
     * merchant's account — never a silent retry. A refusal is `failed`. No
     * answer is `processing`: the sweeper replays the same key.
     */
    public function charge(MerchantChargeStart $start): ChargedMerchantPayment;

    /**
     * V6b: charges the payment a guest-present flow already recorded
     * (`processing`, committed, bound to its card) — the one provider call, keyed
     * by the record (`merchant-payment:<id>:charge`), customer-present. The
     * outcomes are `charge()`'s: an answer, a refusal, `requires_action` with
     * ventPay's own link, or no answer (`processing`, for the sweeper). Mandate
     * caps are not counted for it — the guest is here — and a card that is not
     * attached and in force is not charged.
     *
     * @throws GatewayRequestNotSent nothing left; the payment is canceled
     */
    public function chargeRecorded(string $paymentId): ChargedMerchantPayment;

    /**
     * A Connect event named this charge on this account: the charge is read
     * back from the merchant's account and an off-session payment brought to
     * it. Resolved only through the charge reference ventPay stored, held
     * against the stored account, the world and the amount (B1). `Unknown`:
     * no off-session payment of ours holds it.
     */
    public function settleIntent(string $provider, string $accountReference, string $intentReference, bool $livemode): CheckoutSettlement;

    /**
     * The sweeper (V4b): off-session charges with no provider answer on
     * record, replayed with their own key while the provider still remembers
     * it; and payments the issuer wants the guest for whose hosted page did
     * not open, opened now. Returns how many it moved; failures are logged.
     *
     * A payment the machines cannot decide — no outcome past the key's
     * memory, a replay the guest's mandate no longer covers, a page that would
     * not open for a day — is flagged for a person once (`attention`) and
     * skipped after.
     *
     * @return array{replayed: int, opened: int, attention: int, failed: int}
     */
    public function sweep(): array;

    /**
     * The daily reconciliation (ADR 0012, risk 4): every unsettled payment of
     * OURS created since `$since` — an off-session charge still processing,
     * a hosted page still open — read back from the merchant's account by the
     * reference ventPay stored, in case its event never came. Nothing the
     * merchant sold outside ventPay is ever asked about.
     *
     * @return array{read: int, failed: int}
     */
    public function reconcile(DateTimeInterface $since): array;
}
