<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\SimplePay;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * Minor units in, the provider's own amount out — and back.
 *
 * The core counts in minor units and nothing else (`Money::amountMinor`); this
 * provider states an amount the way an invoice does, so HUF travels as `31000`
 * and EUR as `310.00`. The conversion lives here and only here, because a
 * factor of a hundred applied in two places is a factor of a hundred applied
 * twice somewhere.
 *
 * NEVER A FLOAT. The obvious `$minor / 100` is a float, and a float is the
 * first prohibition — `0.1 + 0.2` is the reason, and a payment request is
 * exactly where it would land. The decimal string is built from integers by
 * division and remainder, so what goes out is what the ledger says.
 *
 * The exponent comes from the `Currency` value object rather than a table of
 * the provider's own: the money kernel already knows HUF has none, and two
 * answers to "how many decimals" is one too many.
 */
final class SimplePayAmounts
{
    /**
     * What we send.
     */
    public function toProvider(Money $amount): string
    {
        $exponent = $amount->currency->exponent;
        $minor = $amount->amountMinor;

        if ($exponent === 0) {
            return (string) $minor;
        }

        $divisor = 10 ** $exponent;
        $sign = $minor < 0 ? '-' : '';
        // `abs` after the sign is taken, so the remainder of a negative amount
        // does not come back negative and print `-3.-50`.
        $minor = abs($minor);

        return $sign.intdiv($minor, $divisor).'.'.str_pad(
            (string) ($minor % $divisor),
            $exponent,
            '0',
            STR_PAD_LEFT
        );
    }

    /**
     * What we read back, held to the currency we asked in.
     *
     * The provider echoes the amount, and echoing is not agreeing: a response
     * that names a different currency is not a smaller problem than a response
     * that names a different number, and both are refused here rather than
     * turned into a `Money` somebody downstream compares against an invoice.
     */
    public function fromProvider(mixed $amount, Currency $currency): Money
    {
        // `mixed`, not `string|int|float`. A `float` in the signature of a
        // money class is the first prohibition, and a contract test enforces
        // it — rightly, because a type hint is a promise that floats are
        // welcome. What is needed here is the opposite: to NOTICE that one
        // arrived and refuse it.
        if (is_float($amount)) {
            // A float reached us from the decoder, which means the provider
            // sent `310.00` unquoted and PHP made it a double. The value is
            // not trustworthy at the last digit, and there is no honest way to
            // round it back — the question is which amount the provider meant,
            // and a float cannot say.
            throw new InvalidArgumentException(
                'SimplePay sent an amount as a floating point number; minor units cannot be recovered from it.'
            );
        }

        if (! is_string($amount) && ! is_int($amount)) {
            throw new InvalidArgumentException('SimplePay sent an amount that is neither text nor an integer.');
        }

        $text = trim((string) $amount);

        if (preg_match('/^-?\d+(\.\d+)?$/', $text) !== 1) {
            throw new InvalidArgumentException("SimplePay sent an amount that is not a number: '{$text}'.");
        }

        $negative = str_starts_with($text, '-');
        $text = ltrim($text, '-');

        [$whole, $fraction] = str_contains($text, '.') ? explode('.', $text, 2) : [$text, ''];

        if (strlen($fraction) > $currency->exponent) {
            // More decimals than the currency has is not a rounding question.
            // `310.005` in EUR is either the provider's bug or ours, and half a
            // cent silently dropped is the kind of difference a reconciliation
            // spends a month finding.
            throw new InvalidArgumentException(
                "SimplePay sent {$text} for {$currency->code}, which has {$currency->exponent} decimal(s)."
            );
        }

        $fraction = str_pad($fraction, $currency->exponent, '0');

        // BEFORE the multiplication, because that is where the float appears.
        // `(int) $whole * 10 ** $exponent` silently becomes a double on
        // overflow, and a double holding a minor unit is the first prohibition
        // — measured: `fromProvider('99999999999999999999.99', EUR)` reached
        // `Money::of()` as a float and raised a TypeError, which is the one
        // exception shape `amountFrom()` promises never escapes.
        // `bccomp` alone. The `strlen($whole) > 18` clause that stood beside it
        // was redundant where it agreed and WRONG where it did not: a
        // zero-padded amount (`0000000000000000000031000`) and a 19-digit
        // forint sum that fits perfectly well were both refused. A false
        // refusal here is not harmless — `amountFrom()` turns it into `null`,
        // `findPaymentIntent()` into "the provider would not say", and a paid
        // invoice goes onto the dunning ladder unsettled.
        if (bccomp(ltrim($whole, '0').$fraction ?: '0', (string) PHP_INT_MAX) > 0) {
            throw new InvalidArgumentException(
                "SimplePay sent an amount larger than any money this system counts: '{$text}'."
            );
        }

        $minor = (int) $whole * (10 ** $currency->exponent) + (int) ($fraction === '' ? '0' : $fraction);

        return Money::of($negative ? -$minor : $minor, $currency);
    }
}
