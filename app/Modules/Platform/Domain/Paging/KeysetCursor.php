<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Paging;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The position in a keyset-paged list: "rows after this `(created_at, id)`".
 *
 * WRITTEN ONCE, HERE, because getting it right took the subscription list
 * three security review rounds — and rounds two and three found my own fixes
 * incomplete. Every admin list pages the same way, and nine hand-copied
 * decoders are nine chances to reintroduce the same bug. Platform\Domain is
 * the layer every module may cross, so the lists use this and do not
 * re-derive it.
 *
 * THE TOKEN LIVES IN A URL, so it is never trusted. What the three rounds
 * established, each as a failure that happened:
 *
 *   1. anything that is not checked reaches Postgres, where a failed cast is
 *      an unhandled 500 — and Laravel writes the bindings into the exception
 *      message, so a token carrying a newline writes a line of the
 *      attacker's choosing into the production log that ventSec's SIEM reads;
 *   2. "a timestamp the parser accepts" is not a check: `Carbon::parse` takes
 *      `now`, `tomorrow`, `@0` and the empty string, and Postgres takes some
 *      of those as timestamps — a DIFFERENT page, silently — and throws on
 *      the rest;
 *   3. an exact format is not enough either: year zero and offsets past
 *      ±15:59 are in the format, round-trip through Carbon byte for byte,
 *      and Postgres refuses both.
 *
 * So the token carries exactly one shape — UTC, microseconds, a uuid — and
 * `decode()` accepts that shape and nothing else, returning null (never an
 * exception) for everything else. A malformed token starts the list from
 * the beginning; it must never return a different page and let somebody
 * believe they have seen the list.
 */
final readonly class KeysetCursor
{
    /** The one timestamp shape a token may carry. */
    private const MOMENT = 'Y-m-d\\TH:i:s.uP';

    /**
     * Generous next to a real token (~80 characters). A ceiling BEFORE any
     * decoding: a megabyte of base64 is not a cursor, and there is no reason
     * to spend memory finding out what else is wrong with it.
     */
    private const MAX_TOKEN = 256;

    private function __construct(
        public Carbon $after,
        public string $id,
    ) {}

    /**
     * The cursor just past this row.
     *
     * REFUSES what `decode()` would refuse. An encoder that issued a token its
     * own decoder rejects would send a reader silently back to page one — the
     * same failure, from the inside.
     */
    public static function at(Carbon $moment, string $id): self
    {
        $utc = $moment->copy()->utc();

        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('A keyset cursor needs a uuid row id.');
        }

        if (! self::inRange($utc)) {
            throw new InvalidArgumentException('A keyset cursor needs a moment between 1970 and 9999.');
        }

        return new self($utc, $id);
    }

    /**
     * The cursor a URL claims to carry, or null for anything malformed.
     */
    public static function decode(?string $token): ?self
    {
        if ($token === null || $token === '' || strlen($token) > self::MAX_TOKEN) {
            return null;
        }

        // Strict mode rejects characters outside the alphabet; it does not
        // require the padding `encode()` strips. The shape checks below are
        // what make the value safe, not the decoder's strictness.
        $decoded = base64_decode(strtr($token, '-_', '+/'), true);

        if ($decoded === false || substr_count($decoded, '|') !== 1) {
            return null;
        }

        [$moment, $id] = explode('|', $decoded, 2);

        if (! Str::isUuid($id)) {
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat(self::MOMENT, $moment);
        } catch (Throwable) {
            return null;
        }

        if ($parsed === null || ! self::inRange($parsed)) {
            return null;
        }

        // ROUND-TRIP THROUGH UTC. `createFromFormat` rolls out-of-range fields
        // over rather than refusing (a Feb 29 that does not exist, a sixtieth
        // second), and accepts any offset — so the value must come back byte
        // for byte AS UTC, the only form `encode()` writes.
        $utc = $parsed->copy()->utc();

        if ($utc->format(self::MOMENT) !== $moment) {
            return null;
        }

        return new self($utc, $id);
    }

    public function encode(): string
    {
        return rtrim(strtr(base64_encode($this->after->format(self::MOMENT).'|'.$this->id), '+/', '-_'), '=');
    }

    /**
     * The two values to bind into `(created_at, id) > (?, ?)`.
     *
     * Formatted here from the parsed moment, never the string that arrived:
     * Postgres only ever receives a value this class wrote.
     *
     * @return array{0: string, 1: string}
     */
    public function boundary(): array
    {
        return [$this->after->format(self::MOMENT), $this->id];
    }

    /**
     * No row predates the Unix epoch, and 9999 is where the four-digit year
     * ends. Postgres refuses year zero; this refuses it first.
     */
    private static function inRange(Carbon $moment): bool
    {
        return $moment->year >= 1970 && $moment->year <= 9999;
    }
}
