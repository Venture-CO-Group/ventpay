<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\UnsupportedAmount;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Rounding;

/**
 * Stripe's idea of an amount, and ours.
 *
 * Specifikáció 6.2, and the whole of it lives here: the domain stores a forint
 * as one minor unit because a forint has no subdivision, while Stripe's API
 * takes HUF in hundredths *and* requires the figure to be a multiple of a
 * hundred. Converting by a hundred satisfies both at once — but only because
 * our exponent is zero, which is why the exponent is checked rather than
 * assumed.
 *
 * A Money with HUF at exponent 2 — a forint stored in fillér — would go out a
 * hundred times too large. That is the mistake the specification calls being
 * wrong twice, and it is refused here rather than discovered on a statement.
 *
 * HUMAN-QUEUE #2 and #21: the rule is taken from Stripe's published
 * documentation and has to be confirmed against the live sandbox before
 * PAYMENTS_LIVE is turned on.
 */
final class StripeAmountMapper
{
    /**
     * Currencies whose Stripe amount is not simply our minor unit, and the
     * factor between the two.
     *
     * @var array<string, int>
     */
    private const SCALED = ['HUF' => 100];

    /**
     * The exponent each scaled currency must have on our side for the factor
     * above to be the whole of the difference.
     *
     * @var array<string, int>
     */
    private const EXPECTED_EXPONENT = ['HUF' => 0];

    public function __construct(private readonly Currencies $currencies) {}

    public function toStripe(Money $amount): int
    {
        if ($amount->amountMinor <= 0) {
            throw UnsupportedAmount::notPositive($amount);
        }

        // Before the multiplication, not after: PHP turns an integer overflow
        // into a float, and a float amount is the first prohibition. The
        // ceiling is far above any real charge, so reaching it means a bug
        // upstream rather than a large customer.
        if ($amount->amountMinor > intdiv(PHP_INT_MAX, max(array_values(self::SCALED)))) {
            throw UnsupportedAmount::tooLarge($amount);
        }

        $code = $amount->currency->code;
        $factor = self::SCALED[$code] ?? 1;

        if ($factor !== 1 && $amount->currency->exponent !== self::EXPECTED_EXPONENT[$code]) {
            throw UnsupportedAmount::wrongExponent($amount, self::EXPECTED_EXPONENT[$code]);
        }

        // Asked of the registry before the call, not after it. Reaching an
        // unknown currency while parsing the response means the charge has
        // already gone through, and the error arrives after the customer's
        // money moved.
        $this->currencies->get($code);

        return $amount->amountMinor * $factor;
    }

    public function fromStripe(int $amount, string $currency): Money
    {
        if ($amount <= 0) {
            throw UnsupportedAmount::notPositive(
                Money::of($amount, $this->currencies->get(strtoupper($currency)))
            );
        }

        return $this->signedFromStripe($amount, $currency);
    }

    /**
     * The same conversion, without the positivity rule.
     *
     * A charge is positive and a response that says otherwise is wrong — which
     * is what fromStripe() is for. The provider's own ledger is a different
     * question: a refund, a payout and a dispute are all negative there, and
     * that is what they mean rather than a fault. Refusing them would make the
     * reconciliation unable to read the one thing it exists to read.
     *
     * Everything else the strict version checks still applies: the scale
     * factor, the divisibility, and the registry's exponent.
     */
    public function signedFromStripe(int $amount, string $currency): Money
    {
        $code = strtoupper($currency);
        $factor = self::SCALED[$code] ?? 1;

        if ($factor !== 1 && $amount % $factor !== 0) {
            // Not rounded: a remainder means the rule this adapter converts by
            // has changed, and rounding would hide that behind a loss too
            // small to notice and too frequent to forgive.
            throw UnsupportedAmount::notDivisible($amount, $code, $factor);
        }

        // The exponent comes from the registry, not from the table above: the
        // table says which conversions this adapter is defined for, and a
        // second copy of the exponent is a second thing to get wrong.
        $registered = $this->currencies->get($code);

        // Checked on the way in as well as out. A HUF configured at exponent 2
        // made `toStripe` refuse — correctly — while `fromStripe` quietly
        // returned a hundredth of the amount: 310,00 Ft where 31 000 was paid.
        if ($factor !== 1 && $registered->exponent !== self::EXPECTED_EXPONENT[$code]) {
            throw UnsupportedAmount::wrongExponent(
                Money::of($amount, $registered),
                self::EXPECTED_EXPONENT[$code],
            );
        }

        return Money::of(intdiv($amount, $factor), $registered);
    }

    public function currencyFor(Money $amount): string
    {
        return strtolower($amount->currency->code);
    }

    /**
     * The provider's own cut, converted for the domain — with the ONE
     * rounding a PSP fee is allowed (HUMAN-QUEUE #97 a, owner decision
     * 2026-10-01).
     *
     * A charge amount is constrained to a whole forint going OUT, by
     * toStripe()'s own divisibility rule — but nothing constrains a FEE
     * coming back the same way: Stripe computes it as a percentage plus a
     * fixed amount, in fillér, and the result is not guaranteed to land on a
     * multiple of a hundred. signedFromStripe() refuses that (correctly, for
     * an amount nobody may invent a figure for) — but a fee is not an
     * amount nobody agreed to; it is a real cost whose only fault is a
     * fractional forint, and CLAUDE.md 5. asks for exactly one rounding,
     * not a refusal to book the money at all.
     *
     * So: HERE, and ONLY here — never in signedFromStripe()/fromStripe(),
     * which stay exact for a charge, a refund or a dispute's own amount, all
     * of which Stripe (and this adapter) require to be whole forints already.
     * Half up, away from zero — the same direction `Rounding` uses
     * everywhere else in this codebase. The Money this method returns is
     * already the FINAL figure: the domain never sees fillér, and nothing
     * downstream may round it a second time.
     *
     * Every other scale passes straight through signedFromStripe()
     * unrounded: an exponent-2 currency's minor unit already IS the
     * domain's, so there is nothing here to round.
     */
    public function feeFromStripe(int $amount, string $currency): Money
    {
        $code = strtoupper($currency);
        $factor = self::SCALED[$code] ?? 1;

        if ($factor === 1) {
            return $this->signedFromStripe($amount, $currency);
        }

        $registered = $this->currencies->get($code);

        if ($registered->exponent !== self::EXPECTED_EXPONENT[$code]) {
            throw UnsupportedAmount::wrongExponent(
                Money::of($amount, $registered),
                self::EXPECTED_EXPONENT[$code],
            );
        }

        return Money::of(Rounding::halfUp($amount, 1, $factor), $registered);
    }
}
