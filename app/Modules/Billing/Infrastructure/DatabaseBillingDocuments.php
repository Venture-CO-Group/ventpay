<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * What can be done to a billing document after the run has written it.
 *
 * Small on purpose. Specifikáció 10.2 makes a finalised document immutable,
 * so there is no edit here and no way to reach one — a correction is a credit
 * note, which is a new document.
 */
final class DatabaseBillingDocuments implements BillingDocuments
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly Outbox $outbox,
    ) {}

    public function find(string $documentId): DocumentRef
    {
        return $this->toRef($this->row($documentId));
    }

    public function finalize(string $documentId): DocumentRef
    {
        $this->database->connection()->transaction(function () use ($documentId): void {
            // Everything inside, and the row held. Read outside, the head and
            // the line total were a snapshot: a tax line written into the
            // draft between the read and the write — which is exactly what M3
            // will do — left the document frozen at 40 000 while the payment
            // instruction on the outbox and the audit row both said 31 000.
            // Money leaving the system at the wrong amount, and an audit entry
            // for a number that never existed.
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            $status = DocumentStatus::from((string) $row->status);

            if (! $status->isMutable()) {
                // Finalising twice would move the freeze to a second moment,
                // and the amounts are supposed to be fixed at the first.
                throw new InvalidArgumentException("Billing document {$documentId} is already {$status->value}.");
            }

            $lineTotal = (int) $this->database->connection()
                ->table('billing_document_lines')
                ->where('billing_document_id', $documentId)
                ->sum('amount_minor');

            if ($lineTotal !== (int) $row->subtotal_minor) {
                // The freeze closes in whatever the head says, and the head is
                // written once by the run while the lines are written after
                // it. This is the last moment the two can be held to each
                // other for the cost of one sum — and it is before the write,
                // where a refusal still means nothing happened.
                throw new InvalidArgumentException(sprintf(
                    'Billing document %s says %d but its lines add up to %d.',
                    $documentId,
                    (int) $row->subtotal_minor,
                    $lineTotal,
                ));
            }

            $now = Date::now();

            $moved = $this->documents()
                ->where('id', $documentId)
                ->where('status', DocumentStatus::Draft->value)
                ->update([
                    'status' => DocumentStatus::Open->value,
                    'finalized_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new InvalidArgumentException("Billing document {$documentId} moved before it could be finalised.");
            }

            // Re-read, and only now. Before the update the amounts could still
            // move — a tax line written into the draft is exactly what M3 will
            // do — and a payment instruction built from the earlier snapshot
            // told M2 to collect a number the document does not say. After it,
            // the freeze trigger refuses every change to them, so this row is
            // the frozen one by definition.
            $frozen = $this->documents()->where('id', $documentId)->first();

            $this->audit->record(
                action: 'billing_document.finalized',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: [
                    'subscription_id' => (string) $frozen->subscription_id,
                    'total_minor' => (int) $frozen->total_minor,
                    'currency' => (string) $frozen->currency,
                ],
            );

            $this->outbox->record(new OutboxEvent('billing_document.finalized', [
                'billing_document_id' => $documentId,
                'subscription_id' => (string) $frozen->subscription_id,
                'customer_id' => (string) $frozen->customer_id,
                'total_minor' => (int) $frozen->total_minor,
                // The split, because the ledger needs it and reading it back
                // would be a second source of truth for a frozen document. The
                // revenue line is the total less the tax; sending only the
                // total would leave the mapping to derive VAT with a rate it
                // must not know (the eleventh prohibition).
                'subtotal_minor' => (int) $frozen->subtotal_minor,
                'tax_minor' => (int) $frozen->tax_minor,
                'discount_minor' => (int) $frozen->discount_minor,
                'currency' => (string) $frozen->currency,
                // The moment the entry belongs to. A relay catching up after
                // an outage must not book Friday's revenue at Monday's rate.
                'occurred_at' => $now->toIso8601String(),
            ]));
        });

        return $this->find($documentId);
    }

    public function markPaid(string $documentId, string $paymentReference): DocumentRef
    {
        $this->database->connection()->transaction(function () use ($documentId, $paymentReference): void {
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            $status = DocumentStatus::from((string) $row->status);

            if ($status === DocumentStatus::Paid) {
                // Already settled. Not an error: a payment confirmed twice —
                // by a webhook and by the call that started it — is the normal
                // case, and raising here would turn a duplicate notification
                // into a failed job that retries for ever.
                return;
            }

            if ($status !== DocumentStatus::Open) {
                // A draft was never issued and a voided document is not owed.
                // Marking either paid would record money against a document
                // that does not claim it.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} is {$status->value}, which cannot be paid."
                );
            }

            $now = Date::now();

            $moved = $this->documents()
                ->where('id', $documentId)
                ->where('status', DocumentStatus::Open->value)
                ->update([
                    'status' => DocumentStatus::Paid->value,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new InvalidArgumentException(
                    "Billing document {$documentId} moved before it could be marked paid."
                );
            }

            $this->audit->record(
                action: 'billing_document.paid',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: [
                    'total_minor' => (int) $row->total_minor,
                    'currency' => (string) $row->currency,
                    // The provider's own reference, so a reconciliation can
                    // find this document from the statement side (M2.4).
                    'payment_reference' => $paymentReference,
                ],
            );

            $this->outbox->record(new OutboxEvent('billing_document.paid', [
                'billing_document_id' => $documentId,
                'customer_id' => (string) $row->customer_id,
                'total_minor' => (int) $row->total_minor,
                'currency' => (string) $row->currency,
                'payment_reference' => $paymentReference,
            ]));
        });

        return $this->find($documentId);
    }

    public function void(string $documentId, string $reason): DocumentRef
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Voiding a billing document needs a reason.');
        }

        $this->database->connection()->transaction(function () use ($documentId, $reason): void {
            // Under the lock, like finalising. The amounts of an open document
            // are frozen so nothing can move here today — but the payload is
            // built from what is read, and reading outside the write is the
            // shape that sent M2 the wrong figure once already.
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            $status = DocumentStatus::from((string) $row->status);

            if ($status !== DocumentStatus::Open) {
                // Only an issued document can be voided, and only once.
                //
                // A draft has nothing to reverse: nothing was issued, and a
                // permanent record of a reversal that never happened is worse
                // than a run somebody fixes. A paid one has money behind it and is
                // a refund, not a void — voiding it sent the ledger a reversal for
                // cash that had actually been collected. An uncollectible one has
                // already been written off, and an already-void one would ask the
                // ledger twice.
                //
                // Specifikáció 10.2's diagram has one edge into void from a live
                // document, and this is it.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} is {$status->value}, and only an open document can be voided."
                );
            }

            $now = Date::now();

            $moved = $this->documents()
                ->where('id', $documentId)
                ->where('status', $status->value)
                ->update([
                    'status' => DocumentStatus::Void->value,
                    'voided_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new InvalidArgumentException("Billing document {$documentId} moved before it could be voided.");
            }

            $this->audit->record(
                action: 'billing_document.voided',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: ['reason' => $reason, 'was' => $status->value],
            );

            // The ledger is asked, not called: its entries are append-only and
            // a reversal that half-happened is worse than one that has not
            // happened yet. The outbox is what makes "worse" impossible.
            $this->outbox->record(new OutboxEvent('billing_document.voided', [
                'billing_document_id' => $documentId,
                'subscription_id' => (string) $row->subscription_id,
                'reason' => $reason,
                'total_minor' => (int) $row->total_minor,
                'currency' => (string) $row->currency,
            ]));
        });

        return $this->find($documentId);
    }

    public function writeOff(string $documentId, string $reason): DocumentRef
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Writing off a billing document needs a reason.');
        }

        $this->database->connection()->transaction(function () use ($documentId, $reason): void {
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            $status = DocumentStatus::from((string) $row->status);

            if ($status === DocumentStatus::Uncollectible) {
                // Already written off. Not an error: the run that writes a
                // document off is a scheduled pass that can be repeated, and
                // raising here would make an ordinary second run fail.
                return;
            }

            if ($status !== DocumentStatus::Open) {
                // A draft was never issued, a paid one was collected, and a
                // voided one was never owed. Writing off any of them would
                // state a loss that did not happen.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} is {$status->value}, and only an open document can be written off."
                );
            }

            $now = Date::now();

            $moved = $this->documents()
                ->where('id', $documentId)
                ->where('status', $status->value)
                ->update([
                    'status' => DocumentStatus::Uncollectible->value,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new InvalidArgumentException(
                    "Billing document {$documentId} moved before it could be written off."
                );
            }

            $this->audit->record(
                action: 'billing_document.uncollectible',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: ['reason' => $reason],
            );

            // The ledger's write-off, from the module that owns the document —
            // and in the same transaction as the status, so the two cannot
            // disagree. Emitted here rather than by the caller, because a
            // status that says written off while no entry exists is exactly
            // the split the outbox is for.
            $this->outbox->record(new OutboxEvent('billing_document.uncollectible', [
                'billing_document_id' => $documentId,
                'subscription_id' => (string) $row->subscription_id,
                'reason' => $reason,
                // The split the ledger mapping needs; without it the entry
                // cannot be built and the relay retries for ever.
                'total_minor' => (int) $row->total_minor,
                'tax_minor' => (int) $row->tax_minor,
                'currency' => (string) $row->currency,
            ]));
        });

        return $this->find($documentId);
    }

    public function credit(string $documentId, Money $amount, string $reason): DocumentRef
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Issuing a credit note needs a reason.');
        }

        if (! $amount->isPositive()) {
            // A zero credit note claims a correction happened and corrects
            // nothing; a negative one is an invoice wearing the wrong name.
            throw new InvalidArgumentException('A credit note has to be for a positive amount.');
        }

        $this->database->connection()->transaction(function () use ($documentId, $amount, $reason): void {
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            $status = DocumentStatus::from((string) $row->status);

            if ($status === DocumentStatus::Draft) {
                // Nothing has been claimed yet, and the amounts can still
                // move. A credit note is a second document saying the first
                // one was wrong — if the first has not said anything, there is
                // nothing to say it about.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} is draft, and a draft is corrected by editing it."
                );
            }

            if ($status === DocumentStatus::Void) {
                // A voided document was never owed. Crediting it would reverse
                // a claim that has already been reversed in full.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} is void, so there is nothing left to credit."
                );
            }

            if ((string) $row->currency !== $amount->currency->code) {
                throw new InvalidArgumentException(sprintf(
                    'Billing document %s is in %s, not %s.',
                    $documentId,
                    (string) $row->currency,
                    $amount->currency->code,
                ));
            }

            $currency = $this->currencies->get((string) $row->currency);
            $creditedSoFar = Money::of((int) $row->credited_total_minor, $currency);
            $remaining = Money::of((int) $row->total_minor, $currency)->minus($creditedSoFar);

            if ($amount->isGreaterThan($remaining)) {
                // Past this line the receivable would go negative: the
                // customer would owe us less than nothing on a document they
                // never overpaid.
                throw new InvalidArgumentException(sprintf(
                    'Cannot credit %s against billing document %s: that is more than the %s still uncredited.',
                    $amount->formatted(),
                    $documentId,
                    $remaining->formatted(),
                ));
            }

            // THE TAX, apportioned rather than computed. The document's tax
            // was frozen when it was finalised, and the rate that produced it
            // may have changed since — so the only honest source is the
            // document itself.
            //
            // Apportioned out of what is LEFT, not out of the original: each
            // credit splits the remaining tax between what it takes and what
            // it leaves behind, using the platform's largest-remainder
            // allocator. That makes the parts add up to the original exactly,
            // however many credit notes the document is cut into — two
            // independent roundings against the original total would not.
            $remainingTax = Money::of((int) $row->tax_minor, $currency)
                ->minus(Money::of((int) $row->credited_tax_minor, $currency));

            [$creditedTax] = $remainingTax->allocate([
                $amount->amountMinor,
                $remaining->minus($amount)->amountMinor,
            ]);

            // WHICH COUNTER-ACCOUNT. Paid means the money is here and has to
            // go back; unpaid means the claim simply stops existing. Stated as
            // two amounts rather than a flag because the mapping takes two
            // amounts — and because the day a document can be part paid, this
            // is the line that changes and nothing else.
            $paid = $status === DocumentStatus::Paid;
            $zero = Money::zero($currency);

            $now = Date::now();

            $moved = $this->documents()
                ->where('id', $documentId)
                ->where('credited_total_minor', (int) $row->credited_total_minor)
                ->update([
                    'credited_total_minor' => $creditedSoFar->plus($amount)->amountMinor,
                    'credited_tax_minor' => (int) $row->credited_tax_minor + $creditedTax->amountMinor,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new InvalidArgumentException(
                    "Billing document {$documentId} was credited concurrently."
                );
            }

            $this->audit->record(
                action: 'billing_document.credited',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: [
                    'reason' => $reason,
                    'total_minor' => $amount->amountMinor,
                    'tax_minor' => $creditedTax->amountMinor,
                    'currency' => $amount->currency->code,
                    'credited_total_minor' => $creditedSoFar->plus($amount)->amountMinor,
                ],
            );

            $this->outbox->record(new OutboxEvent('billing_document.credited', [
                'billing_document_id' => $documentId,
                'subscription_id' => (string) $row->subscription_id,
                'customer_id' => (string) $row->customer_id,
                'reason' => $reason,
                'total_minor' => $amount->amountMinor,
                'tax_minor' => $creditedTax->amountMinor,
                'currency' => $amount->currency->code,
                // The two counter-accounts, as amounts. Their sum is the
                // total, and the mapper's balance check is what proves this
                // split right — for free, on every entry.
                'receivable_relief_minor' => $paid ? $zero->amountMinor : $amount->amountMinor,
                'refund_due_minor' => $paid ? $amount->amountMinor : $zero->amountMinor,
                'occurred_at' => $now->toIso8601String(),
            ]));
        });

        return $this->find($documentId);
    }

    public function reverseVat(string $documentId, string $reason): DocumentRef
    {
        if (trim($reason) === '') {
            // The reason IS the record. Áfa tv. 77. § (7) needs documentary
            // proof, and a reversal with nothing written against it leaves the
            // ledger holding a tax reduction nobody can account for.
            throw new InvalidArgumentException('Reversing VAT needs a reason.');
        }

        $this->database->connection()->transaction(function () use ($documentId, $reason): void {
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            $status = DocumentStatus::from((string) $row->status);

            if ($status !== DocumentStatus::Uncollectible) {
                // On an open document the claim still stands, on a paid one
                // the tax was actually collected, and a credit note takes its
                // own tax base back through its own entry — doing both to one
                // document would reduce the same output tax twice.
                throw new InvalidArgumentException(sprintf(
                    'Billing document %s is %s, and only an uncollectible one has VAT to reverse.',
                    $documentId,
                    $status->value,
                ));
            }

            // Read under the lock, so this is the readable refusal rather
            // than the guard. The guard is the conditional update below, and
            // the trigger behind that — mutation-tested: removing this check
            // alone changes nothing, removing this AND the `whereNull` is what
            // the test catches.
            if ($row->vat_reversed_at !== null) {
                throw new InvalidArgumentException(
                    "The VAT on billing document {$documentId} has already been reversed."
                );
            }

            $tax = (int) $row->tax_minor;

            if ($tax === 0) {
                // Reverse charge, or a zero-rated supply. A zero event would
                // reach the mapper, lose both its lines as zero, and arrive as
                // "an entry needs at least two lines" — a message about the
                // wrong thing, six retries later, in a dead letter.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} carries no VAT, so there is none to reverse."
                );
            }

            $now = Date::now();

            $moved = $this->documents()
                ->where('id', $documentId)
                ->whereNull('vat_reversed_at')
                ->update(['vat_reversed_at' => $now, 'updated_at' => $now]);

            if ($moved === 0) {
                throw new InvalidArgumentException(
                    "The VAT on billing document {$documentId} has already been reversed."
                );
            }

            $this->audit->record(
                action: 'billing_document.vat_reversed',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: [
                    'reason' => $reason,
                    'tax_minor' => $tax,
                    'currency' => (string) $row->currency,
                ],
            );

            $this->outbox->record(new OutboxEvent('billing_document.vat_reversed', [
                'billing_document_id' => $documentId,
                'subscription_id' => (string) $row->subscription_id,
                'reason' => $reason,
                'tax_minor' => $tax,
                'currency' => (string) $row->currency,
                'occurred_at' => $now->toIso8601String(),
            ]));
        });

        return $this->find($documentId);
    }

    private function row(string $documentId): object
    {
        $row = $this->documents()->where('id', $documentId)->first();

        if ($row === null) {
            // "Not in this tenant" reads the same as "does not exist", which
            // is what row level security makes true rather than polite.
            throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
        }

        return $row;
    }

    private function toRef(object $row): DocumentRef
    {
        $currency = $this->currencies->get((string) $row->currency);

        return new DocumentRef(
            id: (string) $row->id,
            subscriptionId: (string) $row->subscription_id,
            customerId: (string) $row->customer_id,
            status: DocumentStatus::from((string) $row->status),
            periodStart: Carbon::parse((string) $row->period_start),
            periodEnd: Carbon::parse((string) $row->period_end),
            subtotal: Money::of((int) $row->subtotal_minor, $currency),
            discount: Money::of((int) $row->discount_minor, $currency),
            tax: Money::of((int) $row->tax_minor, $currency),
            total: Money::of((int) $row->total_minor, $currency),
            finalizedAt: $row->finalized_at === null ? null : Carbon::parse((string) $row->finalized_at),
            voidedAt: $row->voided_at === null ? null : Carbon::parse((string) $row->voided_at),
        );
    }

    private function documents(): Builder
    {
        return $this->database->connection()->table('billing_documents');
    }
}
