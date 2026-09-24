<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\VoidEvent;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Console\Command;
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
 * DATED AT THE VOID, not today: the period and the exchange rate follow when
 * it happened. A void in a month that has since been CLOSED is refused by the
 * poster, as it should be — this reports it and goes on; reopening the month
 * is a person's decision (`ventpay:reopen-period`), not this command's.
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
    ): int {
        $only = $this->option('tenant');
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            [$booked, $already, $nothing, $refused] = $context->runFor($tenant->id, function () use ($documents, $ledger, $tenant): array {
                $counts = [0, 0, 0, 0];
                $cursor = null;

                do {
                    $page = $documents->page($cursor, 100, DocumentStatus::Void);

                    foreach ($page->documents as $document) {
                        if ($document->outstanding()->isZero()) {
                            // Credited in full before the void: every share was
                            // already reversed by the credit notes themselves.
                            $counts[2]++;

                            continue;
                        }

                        $moment = ($document->voidedAt ?? $document->finalizedAt)?->toIso8601String() ?? '';

                        try {
                            $posted = $ledger->handle(new OutboxEvent(
                                VoidEvent::NAME,
                                VoidEvent::payload($document, 'ventpay:ledger-backfill-voids', $moment),
                                VoidEvent::idFor($document->id),
                                $tenant->id,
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
                    '%s: %d reversed now, %d already reversed, %d fully credited before the void, %d refused.',
                    $tenant->slug, $booked, $already, $nothing, $refused,
                ));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
