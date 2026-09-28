<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\VoidEvent;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Books the reversal of every void document the ledger never reversed.
 *
 * `billing_document.voided` had no ledger mapping until the PR #46 review
 * found it: only an open — already booked — document can be voided, and the
 * mapper skips an event it has no mapping for, so each void document's
 * receivable, revenue and VAT stayed in the ledger. Adding the mapping mends
 * the future; the events already relayed were marked done, and their outbox
 * rows are pruned after the retention window. This mends the past.
 *
 * SAFE TO RUN AGAIN, and safe against the relay. It posts under the same
 * deterministic id `void()` now gives the event (`VoidEvent::idFor`), and the
 * poster refuses a second entry for one source event — so a void the relay
 * already reversed is found, not reversed twice.
 *
 * DATED AT THE VOID, not today — the PERIOD follows when it happened. The
 * CONVERSION does not: it uses the finalisation's quotation
 * (`ledger_fx_as_of`), or a foreign-currency reversal leaves a forint residue.
 *
 * A CLOSED MONTH IS REFUSED here, reported, and skipped. The first version
 * said the poster would refuse it; nothing does — the journal has no period
 * lock (HUMAN-QUEUE #70). Reopening the month is a person's decision
 * (`ventpay:reopen-period`), not this command's. A document whose
 * finalisation is dead-lettered is refused too: its booking never happened.
 */
final class VentpayLedgerBackfillVoidsCommand extends Command
{
    protected $signature = 'ventpay:ledger-backfill-voids {--tenant= : Only this tenant}';

    protected $description = 'Book the ledger reversal of void billing documents that were never reversed.';

    public function handle(
        TenantDirectory $tenants,
        TenantContext $context,
        BillingDocumentBrowse $documents,
        PostLedgerEntries $ledger,
        Reconciliation $periods,
    ): int {
        $only = $this->option('tenant');
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            [$booked, $already, $nothing, $refused] = $context->runFor($tenant->id, function () use ($documents, $ledger, $periods, $tenant): array {
                $counts = [0, 0, 0, 0];
                $cursor = null;

                do {
                    $page = $documents->page($cursor, 100, DocumentStatus::Void);

                    foreach ($page->documents as $document) {
                        if ($document->sellsTokens()) {
                            // Booked by `token_package.voided`, written with
                            // the void since the day token documents exist
                            // (M6.4b); the scoped `billing_document.voided`
                            // books nothing. There is no backlog to fill, and
                            // counting it as reversed would be a false claim.
                            $counts[2]++;

                            continue;
                        }

                        if ($document->outstanding()->isZero()) {
                            // Credited in full before the void: every share was
                            // already reversed by the credit notes themselves.
                            $counts[2]++;

                            continue;
                        }

                        try {
                            // A void document has a `voided_at` (a CHECK ties
                            // the two); its absence is corrupt data, not a
                            // reason to book the reversal "now".
                            $voidedAt = $document->voidedAt
                                ?? throw new \RuntimeException('void document without voided_at');

                            // A CLOSED MONTH IS REFUSED, not written into. The
                            // first version's docblock promised the poster
                            // would refuse it — nothing does: the journal has
                            // no period lock, and the poster never reads
                            // `accounting_periods`. So the check is here, in
                            // the tenant's own calendar, where months close.
                            $local = $voidedAt->copy()->setTimezone($tenant->timezone);

                            if ($periods->isClosed((int) $local->format('Y'), (int) $local->format('n'))) {
                                $counts[3]++;
                                $this->error($tenant->slug.': '.$document->id.' was voided in '.$local->format('Y-m')
                                    .', which is closed. Reopen it first (ventpay:reopen-period) if the reversal belongs there.');

                                continue;
                            }

                            // A finalisation not yet PUBLISHED was never
                            // booked — dead-lettered, or still retrying.
                            // "Reversing" it would put a negative receivable
                            // and negative VAT on the book.
                            if ($this->finalisationIsUnbooked($document->id)) {
                                $counts[3]++;
                                $this->error($tenant->slug.': '.$document->id.' has an unbooked finalisation; let the relay book it first.');

                                continue;
                            }

                            $posted = $ledger->handle(new OutboxEvent(
                                VoidEvent::NAME,
                                VoidEvent::payload($document, 'ventpay:ledger-backfill-voids'),
                                VoidEvent::idFor($document->id),
                                $tenant->id,
                                // The period follows the void; the payload's
                                // `ledger_fx_as_of` keeps the finalisation's rate.
                                occurredAt: $voidedAt->toIso8601String(),
                            ));

                            $posted === null ? $counts[1]++ : $counts[0]++;
                        } catch (Throwable $e) {
                            // The class, never the message: a ledger exception
                            // can carry amounts and ids into the log.
                            $counts[3]++;
                            $this->error($tenant->slug.': '.$document->id.' was not booked ('.$e::class.').');
                        }
                    }

                    $cursor = $page->nextCursor;
                } while ($cursor !== null);

                return $counts;
            });

            $failed += $refused;

            if ($booked + $already + $nothing + $refused > 0) {
                $this->line(sprintf(
                    '%s: %d reversed now, %d already reversed, %d with nothing to reverse here (credited in full, or a token package booked by its own event), %d refused.',
                    $tenant->slug, $booked, $already, $nothing, $refused,
                ));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Whether this document's finalisation event has not been published —
     * booked by nobody yet.
     *
     * NOT only the dead letter, which the first version checked: a
     * finalisation still retrying (an FX rate not yet loaded, say) is just as
     * unbooked, and the review measured the reversal going through beside it
     * with a success exit. If that finalisation later dead-letters, the
     * negative balance stays. Read straight from the outbox: it is the relay's
     * own record of what it has delivered.
     */
    private function finalisationIsUnbooked(string $documentId): bool
    {
        return DB::table('outbox_events')
            ->where('name', 'billing_document.finalized')
            ->whereNull('published_at')
            ->whereRaw("payload->>'billing_document_id' = ?", [$documentId])
            ->exists();
    }
}
