<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use RuntimeException;

/**
 * The rate source answered something this adapter cannot read.
 *
 * Distinct from "there is no quotation for that currency": that is an answer,
 * and the staleness rule knows what to do with it. This is an answer whose
 * content makes no sense, and the only correct response is to leave yesterday's
 * quotation standing and try again — never to write a rate derived from a
 * document we did not understand.
 *
 * Distinct too from FxSourceUnavailable, which covers everything that is a
 * property of the *answer* rather than of one quotation — the service down, an
 * error status, a body that is not a rate document at all. This one is per
 * quotation, and the day's other currencies are not implicated by it.
 */
final class FxSourceUnreadable extends RuntimeException
{
    /**
     * @param  list<string>  $currencies  the quotations that could not be read,
     *                                    when this closes out a whole run
     */
    public function __construct(string $message, public readonly array $currencies = [])
    {
        parent::__construct($message);
    }

    public static function because(string $reason): self
    {
        return new self(
            "The exchange rate source could not be read: {$reason}. Yesterday's quotation stands; "
            .'a rate assembled from a document we did not understand is a rate nobody published.'
        );
    }

    /**
     * @param  list<string>  $currencies
     */
    public static function forCurrencies(array $currencies, string $quoteDate): self
    {
        return new self(
            'The '.$quoteDate.' quotations for '.implode(', ', $currencies).' could not be read. '
            .'What could be read was stored; these were not, and no rate was assembled for them.',
            $currencies,
        );
    }

    /**
     * A value from the response, short enough to put in a message.
     *
     * The raw node content is unbounded and comes off the wire: a newline in it
     * forges a log line, and length alone is a log nobody can read afterwards.
     */
    public static function excerpt(string $value): string
    {
        // Invalid UTF-8 first, because `/u` makes preg_replace return null on
        // it — and the `?? ''` that would follow turns the one case where the
        // excerpt matters most into an empty string indistinguishable from a
        // field that was simply blank. Shown as hex, it is still diagnosable.
        if (mb_check_encoding($value, 'UTF-8') === false) {
            return '0x'.substr(bin2hex($value), 0, 32);
        }

        $clean = preg_replace('/[^\PC\n]|\s+/u', ' ', $value) ?? '';

        return mb_strlen($clean) > 32 ? mb_substr($clean, 0, 32).'…' : $clean;
    }
}
