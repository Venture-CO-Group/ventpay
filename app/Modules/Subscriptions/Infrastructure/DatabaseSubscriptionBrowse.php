<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure;

use App\Modules\Subscriptions\Domain\Contracts\SubscriptionBrowse;
use App\Modules\Subscriptions\Domain\SubscriptionPage;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * The subscription base, a page at a time.
 *
 * KEYSET, NOT OFFSET. The cursor is the last row's `(created_at, id)`, and
 * the next page asks for rows after it — so a subscription created while
 * somebody is reading page two does not push a row off it unseen. `offset`
 * would be one line shorter and would lose rows, silently, in exactly the
 * list whose purpose is that somebody notices one.
 *
 * `created_at` ALONE IS NOT A KEY. Two subscriptions created in the same
 * microsecond — a batch import, a test fixture, a retry — would make the
 * comparison ambiguous and the page would either repeat a row or skip one.
 * The id breaks the tie, and the index has to carry both or this reads the
 * whole table to find the page.
 *
 * NO TENANT PREDICATE, and that is deliberate: this runs on the application
 * connection, where row level security applies and `ventpay_app` is neither a
 * superuser nor `BYPASSRLS`. The owner-side readers in the Admin module write
 * the predicate out by hand because THEY may run where the policy does not
 * apply; this one may not.
 */
final readonly class DatabaseSubscriptionBrowse implements SubscriptionBrowse
{
    /**
     * The one timestamp shape a cursor may have, written and required here.
     *
     * Microseconds included, because `created_at` has them and the keyset
     * comparison is only exact if the cursor is.
     */
    private const MOMENT = 'Y-m-d\\TH:i:s.uP';

    public function __construct(private DatabaseManager $database) {}

    public function page(?string $cursor = null, int $limit = 25, ?SubscriptionState $state = null): SubscriptionPage
    {
        // Bounded, because the caller is a URL. Without a ceiling one request
        // asks for the whole base on a database the payment path shares
        // (specifikáció 22).
        $limit = max(1, min($limit, 100));

        $query = $this->database->connection()->table('subscriptions')
            ->orderBy('created_at')
            ->orderBy('id')
            // ONE MORE than asked for. That extra row is how the page knows
            // whether there is a next one without a second count query — and
            // a count would be wrong anyway the moment somebody subscribes
            // between the two statements.
            ->limit($limit + 1);

        if ($state !== null) {
            $query->where('state', $state->value);
        }

        if ($cursor !== null) {
            [$createdAt, $id] = $this->decode($cursor);

            if ($createdAt !== null) {
                // THE BINDING IS OUR OWN STRING, never the decoded one. See
                // `decode()`: the value that reaches Postgres is re-formatted
                // from a parsed `Carbon`, so the database is never asked to
                // interpret something a stranger wrote.
                $query->whereRaw('(created_at, id) > (?, ?)', [$createdAt, $id]);
            }
        }

        $rows = $query->get()->all();

        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new SubscriptionPage(
            subscriptions: array_map(fn (object $row): SubscriptionRef => $this->toRef($row), $rows),
            nextCursor: $hasMore && $last !== null
                ? $this->encode(Carbon::parse((string) $last->created_at), (string) $last->id)
                : null,
        );
    }

    /**
     * BASE64URL, not base64, and the difference is a live bug.
     *
     * The cursor's whole life is spent in a query string. Plain base64 uses
     * `+` and `/`, and a `+` in a query string decodes back to a SPACE — so
     * roughly one cursor in sixteen would have come back mangled, the
     * timestamp would have failed to parse, and the reader would have been
     * sent silently to page one believing they were on page two. Exactly the
     * "a different page, and somebody believes they have seen the list"
     * failure the decoder below refuses to make.
     *
     * The padding goes too: `=` is legal in a query string but reserved, and
     * `base64_decode` in non-strict mode does not need it.
     *
     * ONE FORMAT, OURS. The timestamp is written in `self::MOMENT` rather
     * than in whatever string form the driver happened to hand back, because
     * `decode()` requires that exact format back — and a decoder that accepts
     * exactly one shape is the only kind that cannot be talked into a
     * different page. Microseconds are part of it: `created_at` carries them,
     * and a cursor that rounded them off would re-read or skip the rows
     * sharing a second.
     */
    private function encode(Carbon $moment, string $id): string
    {
        // ALWAYS UTC, so there is exactly one string per instant. `decode()`
        // requires `+00:00` back, which is what shuts out the offsets
        // Carbon accepts and Postgres does not (anything past ±15:59).
        return rtrim(strtr(base64_encode($moment->copy()->utc()->format(self::MOMENT).'|'.$id), '+/', '-_'), '=');
    }

    /**
     * A cursor is an opaque token in a URL, so it is never trusted.
     *
     * A MALFORMED CURSOR STARTS AT THE BEGINNING, it does not throw — a
     * truncated copy-paste or a stale bookmark is ordinary, and a 500 there
     * teaches nobody anything. What it must never do is return a DIFFERENT
     * page and let somebody believe they have seen the list.
     *
     * THE FIRST VERSION ONLY CHECKED THAT IT WAS BASE64 WITH A PIPE IN IT,
     * and everything else went to Postgres, where the timestamp and uuid
     * casts throw. Two things came out of that, and the second is worse:
     *
     *   - an unhandled 500 on a URL anybody can construct;
     *   - Laravel writes the BINDINGS into the exception message, so a cursor
     *     carrying newlines puts attacker-written lines into the production
     *     log — which ventSec's SIEM reads. The reviewer produced a fake
     *     `production.CRITICAL` line that way.
     *
     * So the shape is checked here, before anything reaches the database: a
     * length ceiling, a uuid, and a timestamp in exactly the format
     * `encode()` writes.
     *
     * AND "A TIMESTAMP THE PARSER ACCEPTS" WAS NOT ENOUGH — my first fix
     * stopped there, and it left the blocker alive in a narrower shape.
     * `Carbon::parse` accepts `'now'`, `'tomorrow'`, `'@0'` and the empty
     * string; the RAW decoded value then went on to Postgres, which accepts
     * `'now'` and `'tomorrow'` as timestamps and rejects `'@0'` and `''`. So
     * half of those still threw — the 500 and the log line, back again — and
     * the other half returned a DIFFERENT PAGE, silently, which is the one
     * thing this class promises never to do.
     *
     * The format is exact, so nothing relative or symbolic parses at all.
     * "For good" was the phrase the second fix used, and the third review
     * found two strings that still got through: year zero and offsets past
     * ±15:59, both of which Carbon writes back unchanged and Postgres
     * refuses. So the claim is narrower now and measured: a value reaches the
     * query only if it is the exact UTC string `encode()` would have written
     * for a year between 1970 and 9999.
     *
     * @return array{0: string|null, 1: string}
     */
    private function decode(string $cursor): array
    {
        // A CEILING FIRST, before decoding: a megabyte of base64 is not a
        // cursor, and there is no reason to spend the memory finding out what
        // else is wrong with it. Generous next to the real length (~60).
        if (strlen($cursor) > 256) {
            return [null, ''];
        }

        // Decoded in the same alphabet it was written in, in strict mode —
        // which rejects characters outside the alphabet but, contrary to what
        // this comment used to claim, does NOT require the padding `encode()`
        // strips. (Strict mode also skips whitespace; the shape checks below
        // are what makes the value safe, not the decoder's strictness.)
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false || ! str_contains($decoded, '|')) {
            return [null, ''];
        }

        [$createdAt, $id] = explode('|', $decoded, 2);

        if (! Str::isUuid($id)) {
            return [null, ''];
        }

        try {
            $moment = Carbon::createFromFormat(self::MOMENT, $createdAt);
        } catch (Throwable) {
            return [null, ''];
        }

        if ($moment === null) {
            return [null, ''];
        }

        // A RANGE, because the round-trip alone was the second fix that was
        // not a fix. `0000-01-01T00:00:00.000000+00:00` comes back byte for
        // byte from Carbon, and Postgres refuses it (there is no year zero):
        // the unhandled 500 again. No subscription predates the Unix epoch,
        // and 9999 is where the four-digit format ends.
        if ($moment->year < 1970 || $moment->year > 9999) {
            return [null, ''];
        }

        // ROUND-TRIP THROUGH UTC. `createFromFormat` rolls out-of-range fields
        // over rather than refusing, so the value must come back byte for byte
        // — and it must come back AS UTC, because that is the only form
        // `encode()` writes. An offset of `+99:00` round-trips through Carbon
        // unchanged and Postgres rejects it; converted to UTC it no longer
        // matches, and it never reaches the query.
        if ($moment->copy()->utc()->format(self::MOMENT) !== $createdAt) {
            return [null, ''];
        }

        // FORMATTED HERE, not handed back. The decoded string is byte-equal
        // at this point, so returning it would be safe — but the comment in
        // `page()` says the binding is never the decoded value, and a
        // sentence that is true only by coincidence is the next reviewer's
        // wrong turn.
        return [$moment->copy()->utc()->format(self::MOMENT), $id];
    }

    private function toRef(object $row): SubscriptionRef
    {
        return new SubscriptionRef(
            id: (string) $row->id,
            customerId: (string) $row->customer_id,
            planVersionId: (string) $row->plan_version_id,
            state: SubscriptionState::from((string) $row->state),
            currency: (string) $row->currency,
            billingInterval: (string) $row->billing_interval,
            intervalCount: (int) $row->interval_count,
            anchorAt: Carbon::parse((string) $row->anchor_at),
            previousPeriodStart: $row->previous_period_start === null
                ? null
                : Carbon::parse((string) $row->previous_period_start),
            currentPeriodStart: Carbon::parse((string) $row->current_period_start),
            currentPeriodEnd: Carbon::parse((string) $row->current_period_end),
            trialEnd: $row->trial_end === null ? null : Carbon::parse((string) $row->trial_end),
            cancelAtPeriodEnd: (bool) $row->cancel_at_period_end,
            endedAt: $row->ended_at === null ? null : Carbon::parse((string) $row->ended_at),
            billedThrough: $row->billed_through === null ? null : Carbon::parse((string) $row->billed_through),
        );
    }
}
