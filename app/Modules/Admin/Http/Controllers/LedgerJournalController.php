<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Query\InvalidJournalCursor;
use App\Modules\Ledger\Domain\Query\JournalEntryRow;
use App\Modules\Ledger\Domain\Query\JournalLineRow;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The journal, a page at a time — through `Journal`, the reader the reporting
 * API already uses, with its settledness horizon read ONCE so the page and the
 * "withheld" flag describe the same set.
 *
 * THE FLAG IS SHOWN. Without it a reader cannot tell "that is everything" from
 * "that is everything that has settled": one stuck transaction makes the list
 * quietly short for as long as it stays stuck.
 */
final class LedgerJournalController
{
    public function __invoke(Request $request, AdminScope $scope, Journal $journal, Currencies $currencies): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('LedgerJournal', ['tenant' => null, 'entries' => []]);
        }

        [$page, $withheld, $discarded] = $scope->forTenant($tenantId, function () use ($journal, $request): array {
            $horizon = $journal->settledBelow();
            $cursor = $request->query('cursor');

            $limit = PageSize::from($request->query('limit'));

            $discarded = false;

            try {
                $page = $journal->page(is_string($cursor) ? $cursor : null, $limit, settledBelow: $horizon);
            } catch (InvalidJournalCursor) {
                // Only a cursor we did not issue — not every
                // InvalidArgumentException, which would also swallow a data
                // problem deeper in `page()` and silently start over.
                $discarded = true;
                // `Journal` refuses a cursor it did not issue — the reporting
                // API answers that with a 400. A screen answers it the way
                // every other admin list does: from the beginning. The
                // decoder lets nothing but digits through, so nothing reached
                // the database.
                $page = $journal->page(null, $limit, settledBelow: $horizon);
            }

            return [$page, $journal->withheld(settledBelow: $horizon), $discarded];
        });

        $locale = MoneyDisplay::requestLocale();
        $format = fn (int $minor, string $currency): string => Money::of($minor, $currencies->get($currency))->displayIn($locale);

        return Inertia::render('LedgerJournal', [
            'tenant' => $tenantId,
            'withheld' => $withheld,
            // Said on the page: the link led somewhere this list could not go.
            'cursorDiscarded' => $discarded,
            'entries' => array_map(fn (JournalEntryRow $e): array => [
                'id' => $e->id,
                // No `sequence`: it is global, and the gaps between one
                // tenant's numbers count what the other tenants booked.
                'occurredAt' => $e->occurredAt->toIso8601String(),
                'description' => $e->description,
                'manual' => $e->manual,
                'reversal' => $e->reversesEntryId !== null,
                'lines' => array_map(fn (JournalLineRow $l): array => [
                    'account' => $l->accountCode,
                    'debit' => $l->debitMinor > 0 ? $format($l->debitMinor, $l->currency) : null,
                    'credit' => $l->creditMinor > 0 ? $format($l->creditMinor, $l->currency) : null,
                    // The forint amount is a magnitude; its side is the line's.
                    'huf' => $format($l->hufAmountMinor, 'HUF'),
                    'side' => $l->debitMinor > 0 ? 'debit' : 'credit',
                ], $e->lines),
            ], $page->entries),
            'nextCursor' => $page->nextCursor,
        ]);
    }
}
