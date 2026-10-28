<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Ledger\Domain\Query\JournalEntryRow;
use App\Modules\Ledger\Domain\Query\JournalLineRow;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Http\Problem\Problem;
use App\Modules\Reporting\Domain\Contracts\LedgerReport;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Reporting\Domain\Contracts\SubscriptionsReport;
use App\Modules\Reporting\Domain\RevenueSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

/**
 * The ventOS reporting surface (specifikáció 18.1, 20.1).
 *
 * Read-only, and only GET is registered — a POST to one of these paths gets a
 * 405, which says "this resource exists and is not writable", where a 404
 * would tell the caller they mistyped.
 *
 * Every response carries `provisional`. While `LEDGER_AUTHORITATIVE` is false
 * the figures come from the operational tables rather than from the books, and
 * saying so on each response costs a field; not saying it costs an argument
 * with somebody who made a decision on one.
 */
final class ReportingController extends Controller
{
    public function __construct(
        private readonly RevenueReport $revenue,
        private readonly SubscriptionsReport $subscriptions,
        private readonly LedgerReport $ledger,
    ) {}

    public function revenue(): JsonResponse
    {
        $snapshot = $this->revenue->asOf(Carbon::now());

        return response()->json([
            'as_of' => $snapshot->asOf,
            'monthly' => self::amounts($snapshot->monthly),
            'annual' => self::amounts($snapshot->annual),
            'at_risk' => self::amounts($snapshot->atRisk),
            'ending' => self::amounts($snapshot->ending),
            'monthly_huf' => $snapshot->monthlyHuf->toArrayLocalized(MoneyDisplay::requestLocale()),
            'annual_huf' => $snapshot->annualHuf->toArrayLocalized(MoneyDisplay::requestLocale()),
            'fx' => [
                // What made the forint figures. Without it a number that moved
                // because the rate moved is indistinguishable from a business
                // that grew.
                'rate_ids' => $snapshot->fxRateIds,
                'quote_date' => $snapshot->fxQuoteDate,
                'stale' => $snapshot->fxStale,
                'unconvertible' => $snapshot->unconvertible,
            ],
            'excluded' => self::excluded($snapshot),
            'provisional' => $snapshot->provisional,
        ]);
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after:from'],
        ]);

        // A month back by default: the window a churn figure is usually asked
        // about, and stated in the response so nobody has to guess which one
        // they got.
        $to = isset($validated['to']) ? Carbon::parse($validated['to']) : Carbon::now();
        $from = isset($validated['from']) ? Carbon::parse($validated['from']) : $to->copy()->subMonth();

        if (! $from->lessThan($to)) {
            // `after:from` only guards a `to` that was sent. A lone `from` in
            // the future gave an inverted window, and a 200 on a report whose
            // every figure is zero by construction reads as "nothing happened".
            return Problem::response(
                status: 422,
                type: 'invalid-window',
                title: 'The window ends before it begins.',
                detail: 'The `from` moment must be earlier than `to`, which defaults to now.',
            );
        }

        $snapshot = $this->subscriptions->between($from, $to);

        return response()->json([
            'as_of' => $snapshot->asOf,
            'window' => ['from' => $snapshot->windowStart, 'to' => $snapshot->windowEnd],
            'counts_by_state' => $snapshot->countsByState,
            'started' => $snapshot->started,
            'ended' => $snapshot->ended,
            // The churn denominator, given rather than the ratio: a rate that
            // doubled because the base shrank is a different event from one
            // that doubled because customers left, and the reader can divide.
            'active_at_window_start' => $snapshot->activeAtWindowStart,
            'provisional' => $snapshot->provisional,
        ]);
    }

    public function ledger(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cursor' => ['sometimes', 'string', 'max:200'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after:from'],
        ]);

        $export = $this->ledger->page(
            cursor: $validated['cursor'] ?? null,
            limit: (int) ($validated['limit'] ?? 50),
            from: isset($validated['from']) ? Carbon::parse($validated['from']) : null,
            to: isset($validated['to']) ? Carbon::parse($validated['to']) : null,
        );

        return response()->json([
            'entries' => array_map(self::entry(...), $export->page->entries),
            'next_cursor' => $export->page->nextCursor,
            // Describes the WINDOW, not the page, and is repeated on every
            // page so a reader who started in the middle can still check
            // their own download.
            'trial_balance' => $export->trialBalance,
            'balances' => $export->balances(),
            // A null cursor alone cannot say whether the export is finished.
            'withheld' => $export->withheld,
            'provisional' => $export->provisional,
        ]);
    }

    /**
     * @return array<string, array<string, int|string>>
     */
    private static function excluded(RevenueSnapshot $snapshot): array
    {
        return [
            // Not revenue, and counted rather than hidden: a run rate that
            // silently omits them cannot be reconciled against the customer
            // list.
            'trialing' => ['subscriptions' => $snapshot->trialing],
            'usage_based' => ['subscriptions' => $snapshot->usageBased],
            'unpriced' => ['subscriptions' => $snapshot->unpriced],
        ];
    }

    /**
     * `display` rides beside the raw shape, additively (HUMAN-QUEUE #98) —
     * the request's own language, never a value a client parses back.
     *
     * @param  array<string, Money>  $amounts
     * @return array<string, array<string, int|string>>
     */
    private static function amounts(array $amounts): array
    {
        $locale = MoneyDisplay::requestLocale();

        return array_map(fn (Money $money): array => $money->toArrayLocalized($locale), $amounts);
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(JournalEntryRow $entry): array
    {
        return [
            'id' => $entry->id,
            // The sequence is NOT published. It comes from one global
            // counter, so the gap between two of a tenant's own entries
            // counts what every other tenant booked in between: a daily poll
            // draws the platform's whole transaction volume and its growth.
            // The cursor is opaque and carries it; nobody needs the number.
            'occurred_at' => $entry->occurredAt->toIso8601String(),
            'description' => $entry->description,
            'currency' => $entry->currency,
            'total_minor' => $entry->totalMinor,
            'manual' => $entry->manual,
            'reverses_entry_id' => $entry->reversesEntryId,
            // HUMAN-QUEUE #94 (f): additive. A late event booked into the first
            // open month says here which moment it belonged to.
            'booked_late_from' => $entry->bookedLateFrom?->toIso8601String(),
            'lines' => array_map(fn (JournalLineRow $line): array => [
                'account' => $line->accountCode,
                'debit_minor' => $line->debitMinor,
                'credit_minor' => $line->creditMinor,
                'currency' => $line->currency,
                'huf_amount_minor' => $line->hufAmountMinor,
            ], $entry->lines),
        ];
    }
}
