<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Elavon;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * Minor units in, Elavon's amount object out — and back.
 *
 * Elavon states an amount as a decimal STRING in major units with its
 * currency beside it: `{"amount": "17.50", "currencyCode": "EUR"}`. The
 * exponent comes from the money kernel's `Currency`, so HUF (exponent 0)
 * travels as `"31000"`. VERIFY WITH ELAVON (HUMAN-QUEUE #142 b): the
 * documentation never mentions HUF; whether it wants `"31000"` or
 * `"31000.00"` is a question for the sandbox, and the answer is a change
 * here and nowhere else.
 *
 * Never a float: the string is built from integers by division and remainder,
 * and read back the same way. More decimals than the currency has is refused,
 * not rounded — half a cent dropped silently is a reconciliation finding.
 */
final class ElavonAmounts
{
    /** Elavon's own ceiling: at most nine whole digits. */
    private const MAX_WHOLE_DIGITS = 9;

    /**
     * @return array{amount: string, currencyCode: string}
     */
    public function toProvider(Money $amount): array
    {
        $exponent = $amount->currency->exponent;
        $minor = $amount->amountMinor;

        if ($minor < 0) {
            throw new InvalidArgumentException('Elavon takes no negative amount; a refund is its own transaction.');
        }

        if ($exponent === 0) {
            $text = (string) $minor;
        } else {
            $divisor = 10 ** $exponent;
            $text = intdiv($minor, $divisor).'.'.str_pad((string) ($minor % $divisor), $exponent, '0', STR_PAD_LEFT);
        }

        if (strlen(explode('.', $text)[0]) > self::MAX_WHOLE_DIGITS) {
            throw new InvalidArgumentException('The amount is larger than Elavon accepts.');
        }

        return ['amount' => $text, 'currencyCode' => $amount->currency->code];
    }

    /**
     * The amount object Elavon sent, held to the currency we asked in. Null
     * when it is missing, unreadable or in another currency — no evidence,
     * never a guess.
     */
    public function fromProvider(mixed $total, Currency $currency): ?Money
    {
        if (! is_array($total)) {
            return null;
        }

        $amount = $total['amount'] ?? null;
        $code = $total['currencyCode'] ?? null;

        // A float means the provider sent `17.5` unquoted and the decoder
        // made it a double: the last digit cannot be trusted, so it is not read.
        if (! is_string($amount) || ! is_string($code) || strtoupper($code) !== $currency->code) {
            return null;
        }

        $text = trim($amount);

        if (preg_match('/^\d+(\.\d+)?$/', $text) !== 1) {
            return null;
        }

        [$whole, $fraction] = str_contains($text, '.') ? explode('.', $text, 2) : [$text, ''];

        // Trailing zeros beyond the exponent are the same amount (`31000.00`
        // in HUF); any other digit there is not an amount of this currency.
        $extra = substr($fraction, $currency->exponent);

        if ($extra !== '' && trim($extra, '0') !== '') {
            return null;
        }

        $fraction = str_pad(substr($fraction, 0, $currency->exponent), $currency->exponent, '0');
        $whole = ltrim($whole, '0');

        if (strlen($whole) > self::MAX_WHOLE_DIGITS + 4) {
            return null;
        }

        return Money::of((int) (($whole === '' ? '0' : $whole).$fraction), $currency);
    }
}
