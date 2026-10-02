<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use NumberFormatter;
use RuntimeException;

/**
 * A locale's own way of writing an amount: grouping, decimal separator and
 * currency symbol placement (HUMAN-QUEUE #98, owner decision 2026-10-01).
 *
 * `Money::formatted()` stays what it was — ungrouped, unlocalised, for logs
 * and golden fixtures. This is the presentation decision that docblock says
 * is made "not here": the API's `display` field, in the caller's own
 * language (`SetRequestLocale`, #86's pattern).
 *
 * NEVER A FLOAT. `NumberFormatter::formatCurrency()` takes one, and a float
 * cannot hold a large amount's last minor unit exactly — the first
 * prohibition names this exact failure mode. So this class never calls it.
 * `NumberFormatter` is used only to read what a locale's CLDR data says about
 * a currency — the symbol, the grouping and decimal separator characters,
 * and the pattern that places the symbol before or after the number — and
 * every one of those is a short, fixed string, not the amount. The amount
 * itself is built from `amount_minor` with `bcmath`, grouped by hand, exactly
 * the way `Money::formatted()` already does it without a locale.
 *
 * CURRENCY SPACING. CLDR inserts a space between a number and a currency
 * SYMBOL that looks like a letter (an ISO code such as `HUF`, or `$US`) even
 * when the locale's static pattern carries none — `en`'s pattern is
 * `¤#,##0.00` with no gap, because `$` and `€` need none, but `HUF 12,700`
 * still gets one. `NumberFormatter::getPattern()` does not vary by currency,
 * so this rule is applied by hand: no spacer in the pattern AND the symbol's
 * boundary character is a letter inserts one.
 *
 * `tests/Unit/Money/MoneyDisplayTest.php`'s table does NOT compare against
 * `NumberFormatter::formatCurrency()` (general review, PR #106 follow-up —
 * an earlier version of this paragraph claimed it did, which overstated what
 * the test actually checks: a float-based call inside the SUITE would be the
 * exact thing the first prohibition forbids testing its own absence with).
 * Every expected string in that table is a hand-written literal. Where they
 * came from: `formatCurrency()` run once, by hand, against ICU 78.3 (this
 * repository's linked `intl` build) while writing the test, to read off what
 * CLDR says for a locale/currency pair — the same way a person would read a
 * CLDR chart. A future ICU/CLDR update can shift a separator or a symbol for
 * a locale this class has never been told changed; that shows up as this
 * table going red, not as a silent wrong answer — which is the outcome a
 * fixed, hand-written oracle is for.
 *
 * ONE ROUNDING, STILL. There is none here at all: `amount_minor` already is
 * the rounded amount, and this class only renders its digits.
 */
final class MoneyDisplay
{
    private const DEFAULT_CURRENCY_SPACE = "\u{00A0}";

    /**
     * Where a request's own `display` locale is left for the duration of the
     * request (`SetRequestLocale`, Platform's own `Http` layer — the only
     * thing setting this key).
     *
     * A CONTAINER BINDING, not a request attribute: `requestLocale()` below
     * is called from places that never see the framework's own request
     * object — static response-shaping helpers in other modules' controllers
     * — and this class may not import that namespace either (the Domain
     * layer may not import the transport layer, the same rule that keeps a
     * module's own boundary honest).
     *
     * NOT ASSUMED REQUEST-SCOPED BY THE DEPLOYMENT (general review, PR #106
     * follow-up): an earlier version of this docblock claimed ventPay runs
     * one process per request, with no long-running worker to leak a binding
     * into the next one — true of the plain PHP-FPM deploy this repository
     * ships today, false the day Horizon's queue worker or an Octane worker
     * holds the container across more than one unit of work. `SetRequestLocale`
     * therefore registers this key with `Container::scoped()`, not
     * `Container::instance()`: a scoped binding sits on the container's own
     * `scopedInstances` list, which Octane's worker loop clears between
     * requests (`forgetScopedInstances()`) and Horizon clears between jobs the
     * same way — so a value this middleware never got the chance to overwrite
     * cannot survive into whatever runs next, on any of those deploys.
     */
    public const REQUEST_LOCALE = 'ventpay.money_display_locale';

    /**
     * The request's own `display` locale if one was negotiated, or the
     * product's first supported locale otherwise — a console command, a
     * queued job or a unit test that never ran `SetRequestLocale` still gets
     * a locale rather than a missing-binding error.
     */
    public static function requestLocale(): string
    {
        if (app()->bound(self::REQUEST_LOCALE)) {
            return (string) app(self::REQUEST_LOCALE);
        }

        /** @var list<string> $supported */
        $supported = Config::get('ventpay.locales.supported', ['en']);

        return $supported[0];
    }

    public static function format(Money $money, string $locale): string
    {
        [$prefix, $suffix, $groupSeparator, $decimalSeparator] = self::localeParts($money->currency, $locale);

        $digits = ltrim((string) $money->amountMinor, '-');
        $minorUnits = (string) $money->currency->minorUnits();

        $units = bcdiv($digits, $minorUnits, 0);
        $fraction = bcsub($digits, bcmul($units, $minorUnits, 0), 0);

        $number = self::grouped($units, $groupSeparator);

        if ($money->currency->exponent > 0) {
            $number .= $decimalSeparator.str_pad($fraction, $money->currency->exponent, '0', STR_PAD_LEFT);
        }

        $sign = $money->amountMinor < 0 ? '-' : '';

        return $sign.$prefix.$number.$suffix;
    }

    /**
     * The inverse of `format()` — not a public contract a client may rely on
     * (the OpenAPI `display` field says so explicitly), but this class's own
     * check that it round-trips. Used by the property test, and available to
     * anything else inside ventPay that wants the same guarantee.
     *
     * @internal Not a public contract (general review, PR #106 follow-up): a
     * client must not parse `display` back — the OpenAPI description says so
     * — and nothing outside this class's own tests calls this method today.
     * It stays public only because the property test lives in a separate
     * namespace.
     *
     * VALIDATES, RATHER THAN GUESSES. Garbage in throws
     * `InvalidArgumentException` instead of returning a plausible-looking
     * but wrong number — a silent wrong amount is worse than a loud refusal,
     * on money.
     */
    public static function parse(string $display, Currency $currency, string $locale): int
    {
        [$prefix, $suffix, $groupSeparator, $decimalSeparator] = self::localeParts($currency, $locale);

        $value = $display;
        $negative = str_starts_with($value, '-');

        if ($negative) {
            $value = substr($value, 1);
        }

        if ($prefix !== '') {
            if (! str_starts_with($value, $prefix)) {
                throw new InvalidArgumentException("'{$display}' does not start with the expected '{$prefix}' prefix for {$locale}/{$currency->code}.");
            }

            $value = substr($value, strlen($prefix));
        }

        if ($suffix !== '') {
            if (! str_ends_with($value, $suffix)) {
                throw new InvalidArgumentException("'{$display}' does not end with the expected '{$suffix}' suffix for {$locale}/{$currency->code}.");
            }

            $value = substr($value, 0, -strlen($suffix));
        }

        $value = str_replace($groupSeparator, '', $value);

        if ($currency->exponent > 0) {
            $parts = explode($decimalSeparator, $value, 2);

            if (count($parts) !== 2 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1])) {
                throw new InvalidArgumentException("'{$display}' is not a well-formed {$locale}/{$currency->code} amount.");
            }

            $units = $parts[0];
            $fraction = str_pad(substr($parts[1], 0, $currency->exponent), $currency->exponent, '0');
        } else {
            if (! ctype_digit($value)) {
                throw new InvalidArgumentException("'{$display}' is not a well-formed {$locale}/{$currency->code} amount.");
            }

            $units = $value;
            $fraction = '';
        }

        $digits = $units.$fraction;

        // PHP_INT_MIN SATURATION, HANDLED HONESTLY (general review, PR #106
        // follow-up): `(int)` casting a numeric STRING saturates at
        // PHP_INT_MAX for any magnitude beyond it — `(int) "9223372036854775808"`
        // is `9223372036854775807`, not an overflow error. For every amount
        // but one that is merely a range check away from being wrong instead
        // of refused (handled below); for PHP_INT_MIN's own magnitude,
        // negated, it would silently land ONE TOO HIGH instead of exactly
        // PHP_INT_MIN — the one negative amount this codebase's own type can
        // hold that its positive magnitude cannot. Spelled out as a literal
        // comparison rather than trusted to arithmetic that just proved it
        // cannot be.
        if ($negative && $digits === ltrim((string) PHP_INT_MIN, '-')) {
            return PHP_INT_MIN;
        }

        $limit = $negative ? ltrim((string) PHP_INT_MIN, '-') : (string) PHP_INT_MAX;

        if (bccomp($digits, $limit, 0) > 0) {
            throw new InvalidArgumentException("'{$display}' is out of PHP's integer range for {$locale}/{$currency->code}.");
        }

        $amount = (int) $digits;

        return $negative ? -$amount : $amount;
    }

    /**
     * One `NumberFormatter` per locale/currency pair, not one per `format()`
     * call (general review, PR #106 follow-up): the metadata it reads —
     * symbol, separators, pattern — depends on nothing but the pair, so a
     * second call for the same pair is pure repeated work. Process-lifetime,
     * same as the pair's own CLDR data: nothing ever invalidates an entry,
     * because nothing in a running process changes what CLDR says for `de`
     * and `EUR`.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    private static array $localePartsCache = [];

    /**
     * @return array{0: string, 1: string, 2: string, 3: string} prefix, suffix, grouping separator, decimal separator
     */
    private static function localeParts(Currency $currency, string $locale): array
    {
        $cacheKey = $locale.'|'.$currency->code;

        if (isset(self::$localePartsCache[$cacheKey])) {
            return self::$localePartsCache[$cacheKey];
        }

        $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        // Reads the SYMBOL for the amount's own currency, not the locale's
        // default one — an `en` request pricing a HUF amount gets `HUF`, not
        // the formatter's own `$`.
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency->code);

        $what = "{$locale}/{$currency->code}";
        $symbol = self::stringOrFail($formatter->getSymbol(NumberFormatter::CURRENCY_SYMBOL), "the currency symbol for {$what}");
        $groupSeparator = self::stringOrFail($formatter->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL), "the grouping separator for {$what}");
        $decimalSeparator = self::stringOrFail($formatter->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL), "the decimal separator for {$what}");
        // The POSITIVE sub-pattern only — every locale this class supports
        // carries no `;negative` part of its own, so ICU's implicit rule
        // applies: a negative amount is the positive string with `-`
        // prepended, which `format()` does directly rather than trusting a
        // sub-pattern this codebase has never seen populated.
        $pattern = explode(';', self::stringOrFail($formatter->getPattern(), "the currency pattern for {$what}"), 2)[0];

        [$prefix, $suffix] = self::symbolPlacement($pattern, $symbol);

        return self::$localePartsCache[$cacheKey] = [$prefix, $suffix, $groupSeparator, $decimalSeparator];
    }

    /**
     * `NumberFormatter::getSymbol()`/`getPattern()` are typed `string|false`
     * — ICU reports a failure this way, not with an exception. Left
     * unguarded, `false` would reach `mb_substr()` or a string concatenation
     * a few lines later as a `TypeError`, naming a PHP internal rather than
     * what actually went wrong (general review, PR #106 follow-up).
     */
    private static function stringOrFail(string|false $value, string $what): string
    {
        if ($value === false) {
            throw new RuntimeException("NumberFormatter could not read {$what}.");
        }

        return $value;
    }

    /**
     * @return array{0: string, 1: string} prefix (symbol + spacer, or empty), suffix (spacer + symbol, or empty)
     */
    private static function symbolPlacement(string $pattern, string $symbol): array
    {
        // The capture group is `(¤+)`, one or more: a match guarantees it is
        // non-empty, so the only thing worth asking is whether the SPACER
        // group beside it (`[^#0]*`, which may legitimately be empty — `en`'s
        // pattern carries none) is.
        if (preg_match('/^(¤+)([^#0]*)/u', $pattern, $matches) === 1) {
            $spacer = $matches[2] !== ''
                ? $matches[2]
                : (self::isLetter(mb_substr($symbol, -1)) ? self::DEFAULT_CURRENCY_SPACE : '');

            return [$symbol.$spacer, ''];
        }

        if (preg_match('/([^#0]*)(¤+)$/u', $pattern, $matches) === 1) {
            $spacer = $matches[1] !== ''
                ? $matches[1]
                : (self::isLetter(mb_substr($symbol, 0, 1)) ? self::DEFAULT_CURRENCY_SPACE : '');

            return ['', $spacer.$symbol];
        }

        // Not expected from `NumberFormatter::CURRENCY` for any locale this
        // class supports — a plain space is the least surprising fallback.
        return ['', ' '.$symbol];
    }

    private static function isLetter(string $character): bool
    {
        return preg_match('/\p{L}/u', $character) === 1;
    }

    /**
     * Thousands grouping from the right, in threes — digits only, so a
     * single-byte `strrev` would be safe here too, but walking forward from
     * the computed first group's length reads the same either way and never
     * tempts a future edit to `strrev` the separator along with the digits,
     * which breaks the moment a locale's separator is multi-byte (`U+00A0`,
     * `U+202F`).
     */
    private static function grouped(string $units, string $separator): string
    {
        $length = strlen($units);
        $firstGroupLength = $length % 3 === 0 ? 3 : $length % 3;

        $groups = [substr($units, 0, $firstGroupLength)];

        for ($i = $firstGroupLength; $i < $length; $i += 3) {
            $groups[] = substr($units, $i, 3);
        }

        return implode($separator, $groups);
    }
}
