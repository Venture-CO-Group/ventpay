<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\CreditAppliedEvent;
use App\Modules\Billing\Domain\Documents\CreditNoteRef;
use App\Modules\Billing\Domain\Documents\CreditSplit;
use App\Modules\Billing\Domain\Documents\DocumentNoLongerPayable;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentSource;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Billing\Domain\Documents\LineKind;
use App\Modules\Billing\Domain\Documents\RecoveryEvent;
use App\Modules\Billing\Domain\Documents\RecoverySplit;
use App\Modules\Billing\Domain\Documents\TokenPackageEvents;
use App\Modules\Billing\Domain\Documents\VoidEvent;
use App\Modules\Payments\Domain\Contracts\DisputeLosses;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\TaxTreatment;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
        private readonly DocumentRows $rows,
        private readonly TaxDeterminations $determinations,
        private readonly DisputeLosses $disputeLosses,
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

            if ((string) $row->source === DocumentSource::TokenPackage->value
                && Carbon::parse((string) $row->period_end)->lessThanOrEqualTo(Date::now())) {
                // A token sale's period IS its day of supply. Finalised after
                // it, the invoice would state a supply day the ledger does not
                // book on; the order is abandoned instead (M6.4b). Checked
                // here, under the row's lock, because every caller's own check
                // runs before it and the day can end in between.
                throw new InvalidArgumentException("Billing document {$documentId} sells tokens and its day of supply has passed.");
            }

            if ($row->tax_review_reason !== null) {
                // The tax engine could not decide, so the document carries no
                // tax at all — issuing it would state a zero VAT figure to the
                // tax authority that nobody decided (HUMAN-QUEUE #73). The
                // database refuses it too; this says why in words.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} is waiting for a tax review ({$row->tax_review_reason})."
                );
            }

            // The tax has to be DECIDED, not merely absent-of-a-reason. A draft
            // from before #73 — zero tax, no determination, no review reason —
            // would otherwise be finalised and charged, and only the fiscal
            // issuance would stop, after the money had left (second reviewer,
            // PR #63).
            $determination = $this->determinations->forDocument($documentId);

            if ($determination === null || $determination->treatment === TaxTreatment::ManualReview) {
                throw new InvalidArgumentException(
                    "Billing document {$documentId} has no decided tax determination and cannot be finalised."
                );
            }

            $lineTax = (int) $this->database->connection()
                ->table('billing_document_lines')
                ->where('billing_document_id', $documentId)
                ->sum('tax_amount_minor');

            if ($lineTax !== (int) $row->tax_minor) {
                throw new InvalidArgumentException(sprintf(
                    'Billing document %s states %d tax but its lines carry %d.',
                    $documentId,
                    (int) $row->tax_minor,
                    $lineTax,
                ));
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
                    'subscription_id' => $frozen->subscription_id === null ? null : (string) $frozen->subscription_id,
                    'total_minor' => (int) $frozen->total_minor,
                    'currency' => (string) $frozen->currency,
                ],
            );

            $this->outbox->record(new OutboxEvent('billing_document.finalized', [
                'billing_document_id' => $documentId,
                'source' => (string) $frozen->source,
                'subscription_id' => $frozen->subscription_id === null ? null : (string) $frozen->subscription_id,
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
            ] + $this->ledgerScope($frozen),
                // Deterministic: the ledger finds this entry by it (HUMAN-QUEUE #70).
                FinalizedEvent::idFor($documentId),
            ));

            if ((string) $frozen->source === DocumentSource::TokenPackage->value) {
                // Beside the document's own event, in the same transaction:
                // the ledger books a token document from this one — gross to
                // the receivable, net to the liability, tax to the authority —
                // and steps aside for the other. Apart, one could commit
                // without the other, and the claim would be booked twice or
                // not at all.
                $this->outbox->record(new OutboxEvent(
                    'token_package.purchased',
                    TokenPackageEvents::purchased($this->rows->toRef($frozen), $this->tokenLine($documentId), $now->toIso8601String()),
                    TokenPackageEvents::idFor('token_package.purchased', $documentId),
                ));
            }

            // The customer's own credit settles the document first (#93 (b)),
            // after its finalisation is recorded — the ledger books the
            // claim before anything settles it.
            $this->applyCustomerCredit($frozen, $now);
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

            if ($status === DocumentStatus::Void || $status === DocumentStatus::Credited || $status === DocumentStatus::Uncollectible) {
                // Closed without being paid. Typed, because a settlement that
                // lost the race to this close has real money to raise.
                throw new DocumentNoLongerPayable($documentId, $status);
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
                    // What the payment covered (HUMAN-QUEUE #63): what was
                    // still owed at this moment, which is what collection
                    // charges. A later credit note's split is read from it.
                    'paid_minor' => $this->toRef($row)->outstanding()->amountMinor,
                    // The moment itself (#88): a token lot's lifetime and
                    // the cycle's credit look-back run from it.
                    'paid_at' => $now,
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
                'source' => (string) $row->source,
                'customer_id' => (string) $row->customer_id,
                'total_minor' => (int) $row->total_minor,
                // HUMAN-QUEUE #66, owner decision of 2026-09-20: an ADDITIVE
                // field rather than a changed one. `total_minor` has always
                // meant the document's frozen total — `finalized` and `voided`
                // use it the same way — and `/v1` may be extended but not
                // changed. What credit notes created is a case where the two
                // differ: after a partial credit the customer pays what is
                // OUTSTANDING, not the total, and a consumer app reading
                // `total_minor` as "this much was paid" would overstate it.
                //
                // Named for what it is. This is what was still owed at the
                // moment the document was marked paid — which is exactly what
                // the collection path charges — rather than a claim about a
                // sum this module watched move.
                'outstanding_minor' => $this->toRef($row)->outstanding()->amountMinor,
                'currency' => (string) $row->currency,
                'payment_reference' => $paymentReference,
            ] + $this->ledgerScope($row)));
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
            // The payload and the id come from `VoidEvent`, which the ledger
            // backfill uses too — see there for why the id is deterministic.
            //
            // The name LITERALLY, not `VoidEvent::NAME`: the contract test that
            // every ledger mapping has a producer reads `new OutboxEvent('…'`
            // by design, and would not see a constant.
            $this->outbox->record(new OutboxEvent(
                'billing_document.voided',
                VoidEvent::payload($this->rows->toRef($row), $reason),
                VoidEvent::idFor($documentId),
            ));

            if ((string) $row->source === DocumentSource::TokenPackage->value) {
                // Only an unpaid document is voided, and tokens reach the
                // wallet on payment — nothing reversed here was ever spent.
                $this->outbox->record(new OutboxEvent(
                    'token_package.voided',
                    TokenPackageEvents::voided($this->rows->toRef($row), $this->tokenLine($documentId)),
                    TokenPackageEvents::idFor('token_package.voided', $documentId),
                ));
            }
        });

        return $this->find($documentId);
    }

    public function abandonDraft(string $documentId, string $reason): DocumentRef
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Abandoning a billing document needs a reason.');
        }

        $this->database->connection()->transaction(function () use ($documentId, $reason): void {
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            if ((string) $row->source !== DocumentSource::TokenPackage->value) {
                // A subscription's draft belongs to its period; giving it up is
                // the billing run's decision, not an order's.
                throw new InvalidArgumentException("Billing document {$documentId} is not a token package sale.");
            }

            $status = DocumentStatus::from((string) $row->status);

            if ($status === DocumentStatus::Void && $row->finalized_at === null) {
                return;
            }

            if ($status !== DocumentStatus::Draft) {
                throw new InvalidArgumentException("Billing document {$documentId} is {$status->value}; only a draft can be abandoned.");
            }

            $now = Date::now();

            $this->documents()->where('id', $documentId)->where('status', DocumentStatus::Draft->value)->update([
                'status' => DocumentStatus::Void->value,
                'voided_at' => $now,
                // Only a draft may wait for a review (a CHECK); the reason
                // it was waiting goes into the audit row instead.
                'tax_review_reason' => null,
                'updated_at' => $now,
            ]);

            // No outbox event: nothing was booked, issued or charged, so the
            // ledger, the invoicer and the payment have nothing to hear.
            $this->audit->record(
                action: 'billing_document.abandoned',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: [
                    'reason' => $reason,
                    'tax_review_reason' => $row->tax_review_reason === null ? null : (string) $row->tax_review_reason,
                ],
            );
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

            $this->refuseOnTokenDocument($row, 'written off');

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

            // WHAT IS LEFT, not what the document said. A partly credited
            // document has already given some of its claim back through a
            // credit note's own entry; writing off the original gross would
            // book a loss for money that was formally handed back, and take
            // the same receivable out twice. The second reviewer reproduced
            // that: 12 700 written off after a 5 000 credit note, leaving the
            // receivable at −5 000.
            // The document's own arithmetic, from the document's own object.
            // Repeating the subtraction here was two copies of one rule, and
            // the day one of them changes the other silently does not.
            $ref = $this->toRef($row);
            $outstanding = $ref->outstanding()->amountMinor;
            $outstandingTax = $ref->outstandingTax()->amountMinor;

            if ($outstanding === 0 && (int) $row->credited_total_minor > 0) {
                // Credited in full. There is nothing left to give up on.
                //
                // Guarded on the CREDITED figure and not on the outstanding
                // one alone: a document whose total is zero — a hundred per
                // cent coupon — has always been written off silently, its
                // event dropped by the mapper as entirely zero. Refusing that
                // too would have failed the dunning pass on a document it had
                // every right to close, which is what the first version of
                // this check did.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} has been credited in full, so there is nothing to write off."
                );
            }

            $now = Date::now();

            $moved = $this->documents()
                ->where('id', $documentId)
                ->where('status', $status->value)
                ->update([
                    'status' => DocumentStatus::Uncollectible->value,
                    // The moment, not just the state. The reversal queue is
                    // ordered by it, and `updated_at` — which moves on any
                    // write at all — sorted the oldest claim to the bottom.
                    'written_off_at' => $now,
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
                'total_minor' => $outstanding,
                'tax_minor' => $outstandingTax,
                'currency' => (string) $row->currency,
                // What the document originally said, so a reader can see why
                // the loss is smaller than the invoice. Not used by the
                // mapping: the entry is about what was lost.
                'document_total_minor' => (int) $row->total_minor,
                'credited_total_minor' => (int) $row->credited_total_minor,
                'occurred_at' => $now->toIso8601String(),
            ]));
        });

        return $this->find($documentId);
    }

    public function credit(string $documentId, Money $amount, string $reason, string $idempotencyKey): DocumentRef
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Issuing a credit note needs a reason.');
        }

        if (trim($idempotencyKey) === '') {
            // The third prohibition. A credit note is exactly what a
            // double-submitted form issues twice, and without a key the only
            // thing between a mistake and a second one is the remainder.
            throw new InvalidArgumentException('Issuing a credit note needs an idempotency key.');
        }

        if (! $amount->isPositive()) {
            // A zero credit note claims a correction happened and corrects
            // nothing; a negative one is an invoice wearing the wrong name.
            throw new InvalidArgumentException('A credit note has to be for a positive amount.');
        }

        $this->database->connection()->transaction(function () use ($documentId, $amount, $reason, $idempotencyKey): void {
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            $this->refuseOnTokenDocument($row, 'credited');

            $checked = $this->creditable($row, $documentId, $amount, $idempotencyKey);

            if ($checked === null) {
                return;
            }

            [$status, $currency, $remaining] = $checked;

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

            $this->recordCredit($row, $documentId, $status, $currency, $amount, $creditedTax, $reason, $idempotencyKey);
        });

        return $this->find($documentId);
    }

    public function creditTokenSale(string $documentId, Money $net, string $reason, string $idempotencyKey): CreditNoteRef
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Issuing a credit note needs a reason.');
        }

        if (trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('Issuing a credit note needs an idempotency key.');
        }

        if (! $net->isPositive()) {
            throw new InvalidArgumentException('A credit note has to be for a positive amount.');
        }

        $this->database->connection()->transaction(function () use ($documentId, $net, $reason, $idempotencyKey): void {
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            if ((string) $row->source !== DocumentSource::TokenPackage->value) {
                throw new InvalidArgumentException("Billing document {$documentId} is not a token package sale.");
            }

            // A retry first, before anything is computed from what the first
            // attempt has already credited. The net is the fingerprint.
            $existing = $this->credits()
                ->where('billing_document_id', $documentId)
                ->where('idempotency_key', $idempotencyKey)
                ->first(['amount_minor', 'tax_minor']);

            if ($existing !== null) {
                if ((int) $existing->amount_minor - (int) $existing->tax_minor !== $net->amountMinor
                    || (string) $row->currency !== $net->currency->code) {
                    throw new InvalidArgumentException("Credit note key {$idempotencyKey} was already used on billing document {$documentId} for another net.");
                }

                return;
            }

            if ((string) $row->currency !== 'HUF' || $net->currency->code !== 'HUF') {
                // Token sales are forint only (M6.4b plan, 5.6).
                throw new InvalidArgumentException("Billing document {$documentId} is not a forint token sale.");
            }

            $currency = $this->currencies->get((string) $row->currency);

            // The tax on the unspent net: the standing tax, in the share the
            // unspent net is of the standing net — one rounding, here. The
            // gross follows from the two, rather than the other way round,
            // because the net is the figure that must be exact: it is what
            // leaves the liability.
            $standingTax = Money::of((int) $row->tax_minor - (int) $row->credited_tax_minor, $currency);
            $standingNet = Money::of((int) $row->total_minor - (int) $row->credited_total_minor, $currency)->minus($standingTax);

            if ($net->isGreaterThan($standingNet)) {
                throw new InvalidArgumentException(sprintf(
                    'Cannot credit a net of %s against billing document %s: only %s of its net is still uncredited.',
                    $net->formatted(),
                    $documentId,
                    $standingNet->formatted(),
                ));
            }

            [$creditedTax] = $standingTax->allocate([$net->amountMinor, $standingNet->minus($net)->amountMinor]);
            $amount = $net->plus($creditedTax);

            $checked = $this->creditable($row, $documentId, $amount, $idempotencyKey);

            if ($checked === null) {
                return;
            }

            [$status] = $checked;

            if ($status !== DocumentStatus::Paid) {
                // Tokens reach the wallet on payment; an unpaid token document
                // has nothing spent or unspent to credit — it is voided.
                throw new InvalidArgumentException("Billing document {$documentId} is {$status->value}; an unpaid token sale is voided, not credited.");
            }

            $credit = $this->recordCredit($row, $documentId, $status, $currency, $amount, $creditedTax, $reason, $idempotencyKey);

            // The ledger books a token sale's credit from this one: the
            // liability (2300) released, not revenue. Beside the document's
            // own event, which carries the scope and steps aside.
            $this->outbox->record(new OutboxEvent(
                'token_package.credited',
                [
                    'credit_id' => $credit['id'],
                    'billing_document_id' => $documentId,
                    'package_id' => (string) $this->tokenLine($documentId)->token_package_id,
                    'total_minor' => $amount->amountMinor,
                    'tax_minor' => $creditedTax->amountMinor,
                    'receivable_relief_minor' => $credit['relief'],
                    'refund_due_minor' => $credit['refund_due'],
                    'currency' => $currency->code,
                    'occurred_at' => $credit['at'],
                    // Its OWN day's rate (#70 b, ADR 0011), like the document
                    // credit below; the receivable's difference is realised.
                    'ledger_fx_as_of' => $credit['at'],
                ],
                TokenPackageEvents::idFor('token_package.credited', $credit['id']),
            ));
        });

        // The credit note under this key — the one just written, or the one
        // a retry found.
        $creditId = (string) $this->credits()
            ->where('billing_document_id', $documentId)
            ->where('idempotency_key', $idempotencyKey)
            ->value('id');

        return $this->creditNote($creditId);
    }

    /**
     * The checks every credit note passes: the key (a retry returns null —
     * nothing to do), the status, the currency, and that the amount fits in
     * what is still uncredited.
     *
     * @return array{0: DocumentStatus, 1: Currency, 2: Money}|null
     */
    private function creditable(object $row, string $documentId, Money $amount, string $idempotencyKey): ?array
    {
        $existing = $this->credits()
            ->where('billing_document_id', $documentId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            // THE SAME KEY HAS TO MEAN THE SAME OPERATION. Returning
            // quietly whatever the caller asked for the second time is a
            // false success: an operator who mistypes 9 999, notices, and
            // resubmits the corrected form — same form, same key — is told
            // it worked while the first, wrong figure stands.
            //
            // This is the house rule, not a new one. `RequireIdempotencyKey`
            // fingerprints the request and answers 422 when the same key
            // arrives with a different one; the only reason the kernel does
            // not cover this path is that it guards HTTP and a credit note
            // can be issued from a command. The second reviewer reproduced
            // the swallow.
            //
            // The AMOUNT and its currency are the fingerprint. The reason
            // is prose about the same operation, and refusing a retry
            // because somebody tidied the wording would make the key
            // useless for the thing it is for.
            if ((int) $existing->amount_minor !== $amount->amountMinor
                || (string) $existing->currency !== $amount->currency->code) {
                throw new InvalidArgumentException(sprintf(
                    'Credit note key %s was already used on billing document %s for %s, not %s.',
                    $idempotencyKey,
                    $documentId,
                    Money::of((int) $existing->amount_minor, $this->currencies->get((string) $existing->currency))->formatted(),
                    $amount->formatted(),
                ));
            }

            return null;
        }

        $status = DocumentStatus::from((string) $row->status);

        // AN ALLOW-LIST, not a list of refusals. The first version of this
        // named `draft` and `void` and let `uncollectible` through — and a
        // written-off document has already had its full gross taken out of
        // the receivable, so crediting it took the same claim out twice
        // and, with the VAT reversal, reduced the same output tax twice.
        // The second reviewer reproduced exactly that.
        if ($status !== DocumentStatus::Open && $status !== DocumentStatus::Paid) {
            throw new InvalidArgumentException(sprintf(
                'Billing document %s is %s; only an open or paid document can be credited. %s',
                $documentId,
                $status->value,
                match ($status) {
                    DocumentStatus::Draft => 'A draft is corrected by editing it.',
                    DocumentStatus::Void => 'A voided document has already been reversed in full.',
                    DocumentStatus::Credited => 'A fully credited document has nothing left to credit.',
                    default => 'A written-off document has already had its whole gross taken out of the receivable.',
                },
            ));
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

        return [$status, $currency, $remaining];
    }

    /**
     * Write the credit note, move the document's credited figures, audit it
     * and announce it.
     *
     * @return array{id: string, relief: int, refund_due: int, at: string}
     */
    private function recordCredit(
        object $row,
        string $documentId,
        DocumentStatus $status,
        Currency $currency,
        Money $amount,
        Money $creditedTax,
        string $reason,
        string $idempotencyKey,
    ): array {
        $creditedSoFar = Money::of((int) $row->credited_total_minor, $currency);

        // WHICH COUNTER-ACCOUNT, from what was PAID rather than from the
        // status (HUMAN-QUEUE #63) — see `CreditSplit`.
        //
        // `paid_minor` is what the payment SETTLED on this document, not the
        // money that arrived: a charge that raced a credit note brings in more
        // than it settles, and that difference is `money_exceeds_outstanding`
        // for a person to give back, not something a credit note refunds.
        //
        // And net of LOST CHARGEBACKS (#87): that money already went back to
        // the customer through their bank, and the lost dispute re-opened the
        // claim. A credit note after it relieves the claim; booking a refund
        // (2400) for it would pay the same money back twice.
        $releasedSoFar = (int) $this->credits()->where('billing_document_id', $documentId)->sum('receivable_relief_minor');
        $standing = (int) $row->total_minor - (int) $row->paid_minor + $this->disputeLosses->lostOn($documentId) - $releasedSoFar;

        $split = CreditSplit::ofStandingClaim($amount, Money::of($standing, $currency));
        $relief = $split->relief;
        $refundDue = $split->refundDue;

        $now = Date::now();

        // The credit note itself, as a row. The running totals below are
        // the accumulator the limit check reads under the lock; THIS is
        // the record, and the unique index on the key is what makes a
        // retry a retry.
        $creditId = (string) Str::uuid();

        $this->credits()->insert([
            'id' => $creditId,
            'tenant_id' => (string) $row->tenant_id,
            'billing_document_id' => $documentId,
            'amount_minor' => $amount->amountMinor,
            'tax_minor' => $creditedTax->amountMinor,
            'receivable_relief_minor' => $relief->amountMinor,
            'refund_due_minor' => $refundDue->amountMinor,
            'currency' => $amount->currency->code,
            'reason' => $reason,
            'idempotency_key' => $idempotencyKey,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $creditedTotal = $creditedSoFar->plus($amount);

        // HUMAN-QUEUE #65: an UNPAID document credited down to nothing is no
        // longer open — it owes nothing, and the status says so to a reader
        // that never asks the outstanding amount. A paid one stays paid.
        $ends = $status === DocumentStatus::Open && $creditedTotal->amountMinor === (int) $row->total_minor;

        $this->documents()
            ->where('id', $documentId)
            ->update([
                'credited_total_minor' => $creditedTotal->amountMinor,
                'credited_tax_minor' => (int) $row->credited_tax_minor + $creditedTax->amountMinor,
                'updated_at' => $now,
            ] + ($ends ? ['status' => DocumentStatus::Credited->value] : []));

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
                'credited_total_minor' => $creditedTotal->amountMinor,
                // So an audit reader can find the `billing_document_credits`
                // row this entry belongs to — and so a swallowed retry is
                // traceable to the operation it repeated.
                'idempotency_key' => $idempotencyKey,
            ] + ($ends ? ['status_from' => $status->value, 'status_to' => DocumentStatus::Credited->value] : []),
        );

        $this->outbox->record(new OutboxEvent('billing_document.credited', [
            // The credit note's own id. Invoicing keys its fiscal
            // correction on it (HUMAN-QUEUE #62) — a document can be
            // credited many times, and a correction that named only the
            // document could not say which credit note it corrects.
            'credit_id' => $creditId,
            'billing_document_id' => $documentId,
            'source' => (string) $row->source,
            'subscription_id' => $row->subscription_id === null ? null : (string) $row->subscription_id,
            'customer_id' => (string) $row->customer_id,
            'reason' => $reason,
            'total_minor' => $amount->amountMinor,
            'tax_minor' => $creditedTax->amountMinor,
            'currency' => $amount->currency->code,
            // The two counter-accounts, as amounts. Their sum is the
            // total, and the mapper's balance check is what proves this
            // split right — for free, on every entry.
            'receivable_relief_minor' => $relief->amountMinor,
            'refund_due_minor' => $refundDue->amountMinor,
            'occurred_at' => $now->toIso8601String(),
            // The credit note's OWN day's rate (HUMAN-QUEUE #70 b, owner
            // decision of 2026-10-15, replacing that of 2026-09-28): revenue
            // and VAT come off at the correction's rate; the forint difference
            // that leaves on the receivable is realised against 4800/5400
            // (ADR 0011), not left as a residue.
            'ledger_fx_as_of' => $now->toIso8601String(),
        ] + $this->ledgerScope($row)));

        return [
            'id' => $creditId,
            'relief' => $relief->amountMinor,
            'refund_due' => $refundDue->amountMinor,
            'at' => $now->toIso8601String(),
        ];
    }

    public function recordRecovery(string $documentId, string $paymentId, Money $arrived, ?Carbon $settledAt): void
    {
        $this->database->connection()->transaction(function () use ($documentId, $paymentId, $arrived, $settledAt): void {
            // The document's lock — the one `reverseVat()` takes — so a VAT
            // reversal and a recovery cannot interleave (A13 reviews).
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null || (string) $row->status !== DocumentStatus::Uncollectible->value) {
                return;
            }

            if ($arrived->currency->code !== (string) $row->currency) {
                // Settled in another currency than the claim (an EUR invoice paid
                // in forints): no split across two currencies is honest. The
                // alarm (`payment.money_after_close`) already stands; a person
                // books it.
                Log::error('Money on a written-off claim arrived in another currency; it was not booked as a recovery.', [
                    'billing_document_id' => $documentId,
                    'payment_id' => $paymentId,
                ]);

                return;
            }

            $split = RecoverySplit::of($this->toRef($row), (int) $row->recovered_minor, (int) $row->recovered_tax_minor, $arrived);
            $target = $row->vat_reversed_at === null ? 'receivable' : 'restored';
            $now = Date::now();

            // The durable once-per-payment mark, first: a replay inserts
            // nothing and books nothing.
            $inserted = $this->database->connection()->table('billing_document_recoveries')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'tenant_id' => (string) $row->tenant_id,
                'billing_document_id' => $documentId,
                'payment_id' => $paymentId,
                'currency' => $arrived->currency->code,
                'amount_minor' => $arrived->amountMinor,
                'net_minor' => $split->net->amountMinor,
                'tax_minor' => $split->tax->amountMinor,
                'excess_minor' => $split->excess->amountMinor,
                'tax_target' => $target,
                'created_at' => $now,
            ]);

            if ($inserted === 0) {
                return;
            }

            $recovered = $split->net->amountMinor + $split->tax->amountMinor;

            if ($recovered > 0) {
                $this->documents()->where('id', $documentId)->update([
                    'recovered_minor' => (int) $row->recovered_minor + $recovered,
                    'recovered_tax_minor' => (int) $row->recovered_tax_minor + $split->tax->amountMinor,
                    'updated_at' => $now,
                ]);
            }

            $this->audit->record(
                action: RecoveryEvent::NAME,
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: ['payment_id' => $paymentId, 'amount_minor' => $arrived->amountMinor, 'net_minor' => $split->net->amountMinor, 'tax_minor' => $split->tax->amountMinor, 'excess_minor' => $split->excess->amountMinor, 'tax_target' => $target],
            );

            $this->outbox->record(new OutboxEvent(RecoveryEvent::NAME, [
                'billing_document_id' => $documentId,
                'payment_id' => $paymentId,
                'amount_minor' => $arrived->amountMinor,
                'currency' => $arrived->currency->code,
                'ledger_recovered_net_minor' => $split->net->amountMinor,
                'ledger_restored_tax_minor' => $target === 'restored' ? $split->tax->amountMinor : 0,
                'ledger_receivable_tax_minor' => $target === 'receivable' ? $split->tax->amountMinor : 0,
                'ledger_excess_minor' => $split->excess->amountMinor,
                'ledger_fx_as_of' => ($settledAt ?? $now)->toIso8601String(),
            ], RecoveryEvent::idFor($paymentId)));
        });
    }

    public function wasRecovery(string $paymentId): bool
    {
        return $this->database->connection()->table('billing_document_recoveries')->where('payment_id', $paymentId)->exists();
    }

    public function reverseVat(string $documentId, string $reason, string $operator): DocumentRef
    {
        if (trim($operator) === '') {
            // The audit actor on a console run is the system, so without this
            // the trail would say why the output tax fell and not who decided
            // it should. This is a stated name, not an authenticated identity
            // — and the audit row says which it is.
            throw new InvalidArgumentException('Reversing VAT needs the name of the person deciding.');
        }

        if (trim($reason) === '') {
            // The reason IS the record. Áfa tv. 77. § (7) needs documentary
            // proof, and a reversal with nothing written against it leaves the
            // ledger holding a tax reduction nobody can account for.
            throw new InvalidArgumentException('Reversing VAT needs a reason.');
        }

        $this->database->connection()->transaction(function () use ($documentId, $reason, $operator): void {
            $row = $this->documents()->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
            }

            $this->refuseOnTokenDocument($row, 'VAT-reversed');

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

            // THE OUTSTANDING TAX, not the document's frozen figure. Whatever
            // a credit note took back has already reduced the output tax
            // through its own `2100 debit` line; reversing the original would
            // reduce the same tax twice. The second reviewer reproduced that
            // too: 2 700 reversed after a credit note had already taken 1 063.
            // Less what a recovery already brought back (#91, A13 reviews): that
            // tax was paid, and reversing it as well would under-declare. Read
            // under the same lock a recovery takes, so the two cannot interleave.
            $tax = $this->toRef($row)->outstandingTax()->amountMinor - (int) $row->recovered_tax_minor;

            if ($tax <= 0) {
                // Reverse charge, a zero-rated supply, or a document whose tax
                // has already gone back with its credit notes. A zero event
                // would reach the mapper, lose both its lines as zero, and
                // arrive as "an entry needs at least two lines" — a message
                // about the wrong thing, six retries later, in a dead letter.
                throw new InvalidArgumentException(
                    "Billing document {$documentId} has no VAT left to reverse."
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
                    // Stated, not authenticated: a console run has no signed-in
                    // member, and an audit row that implied one would be worse
                    // than one that says where the name came from.
                    'stated_operator' => $operator,
                    'tax_minor' => $tax,
                    'document_tax_minor' => (int) $row->tax_minor,
                    'currency' => (string) $row->currency,
                ],
            );

            $this->outbox->record(new OutboxEvent('billing_document.vat_reversed', [
                'billing_document_id' => $documentId,
                'subscription_id' => (string) $row->subscription_id,
                'reason' => $reason,
                'stated_operator' => $operator,
                'tax_minor' => $tax,
                'currency' => (string) $row->currency,
                'occurred_at' => $now->toIso8601String(),
            ]));
        });

        return $this->find($documentId);
    }

    public function creditNote(string $creditId): CreditNoteRef
    {
        $row = $this->credits()->where('id', $creditId)->first();

        if ($row === null) {
            // "Not in this tenant" reads the same as "does not exist", which
            // is what row level security makes true rather than polite.
            throw new InvalidArgumentException("No credit note {$creditId} in this tenant.");
        }

        $currency = $this->currencies->get((string) $row->currency);

        return new CreditNoteRef(
            id: (string) $row->id,
            billingDocumentId: (string) $row->billing_document_id,
            amount: Money::of((int) $row->amount_minor, $currency),
            tax: Money::of((int) $row->tax_minor, $currency),
            receivableRelief: Money::of((int) $row->receivable_relief_minor, $currency),
            refundDue: Money::of((int) $row->refund_due_minor, $currency),
            reason: (string) $row->reason,
            idempotencyKey: (string) $row->idempotency_key,
            issuedAt: Carbon::parse((string) $row->created_at),
        );
    }

    public function awaitingVatReversal(): array
    {
        return $this->documents()
            ->where('status', DocumentStatus::Uncollectible->value)
            ->whereNull('vat_reversed_at')
            // Nothing to reverse on a document that carried no VAT — reverse
            // charge, or one whose tax has already gone back with its credit
            // notes. Listing those would be a queue that can never empty.
            // Less what a recovery brought back (#91): a fully recovered claim has
            // nothing to reverse, and listing it would be a worklist that never empties.
            ->whereRaw('tax_minor > credited_tax_minor + recovered_tax_minor')
            // By WHEN IT WAS WRITTEN OFF. `updated_at` moves on any write —
            // a dunning pass, a credit note — so a claim given up on a year
            // ago and touched last week sorted to the bottom of a list whose
            // whole purpose is to surface exactly that one.
            ->orderBy('written_off_at')
            // And then by id, because the column is second-resolution: two
            // claims written off in the same second would otherwise come back
            // in whatever order the plan happened to produce, and a worklist
            // that reshuffles between two runs is one an operator cannot work
            // down.
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): DocumentRef => $this->toRef($row))
            ->all();
    }

    /**
     * Settle what this document says from the customer's own credit, oldest
     * first (HUMAN-QUEUE #93 (b), owner decision 2026-10-15): a refund that came
     * back is paid out on the next invoice it covers WHOLE, which it then pays
     * — no charge. Under the credits' lock and the document's (held by
     * `finalize()`), in the document's currency only.
     */
    private function applyCustomerCredit(object $document, Carbon $now): void
    {
        $outstanding = $this->rows->toRef($document)->outstanding();

        if (! $outstanding->isPositive()) {
            return;
        }

        $credits = $this->database->connection()->table('customer_credits')
            ->where('customer_id', (string) $document->customer_id)
            ->where('currency', (string) $document->currency)
            ->where('remaining_minor', '>', 0)
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'remaining_minor', 'source_refund_id']);

        // The WHOLE document or nothing (A15 security review): a part-settled
        // open document would need every credit note, void, write-off and VAT
        // reversal to account for the part — none of them does, and a wrong
        // guess there is a wrong book. A credit smaller than the next document
        // waits for one it covers.
        if ($credits->sum(fn (object $credit): int => (int) $credit->remaining_minor) < $outstanding->amountMinor) {
            return;
        }

        $left = $outstanding->amountMinor;
        $used = [];

        foreach ($credits as $credit) {
            $take = min((int) $credit->remaining_minor, $left);

            $this->database->connection()->table('customer_credits')->where('id', $credit->id)->update([
                'remaining_minor' => (int) $credit->remaining_minor - $take,
                'updated_at' => $now,
            ]);

            $used[] = ['credit_id' => (string) $credit->id, 'refund_id' => (string) $credit->source_refund_id, 'amount_minor' => $take];
            $left -= $take;

            if ($left === 0) {
                break;
            }
        }

        $applied = $outstanding->amountMinor - $left;
        $documentId = (string) $document->id;

        $this->documents()->where('id', $documentId)->update([
            'credit_applied_minor' => (int) $document->credit_applied_minor + $applied,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: CreditAppliedEvent::NAME,
            resourceType: 'billing_document',
            resourceId: $documentId,
            actor: $this->actors->actor(),
            changes: ['amount_minor' => $applied, 'currency' => (string) $document->currency, 'credits' => $used],
        );

        // 2400 D / 1200 K: what we owed the customer settles what they owe
        // us. Not a discount — revenue and VAT stay what the invoice says.
        $this->outbox->record(new OutboxEvent(CreditAppliedEvent::NAME, [
            'billing_document_id' => $documentId,
            'customer_id' => (string) $document->customer_id,
            'amount_minor' => $applied,
            'currency' => (string) $document->currency,
            'occurred_at' => $now->toIso8601String(),
        ], CreditAppliedEvent::idFor($documentId)));

        $this->markPaid($documentId, 'customer_credit');
    }

    /**
     * The document's events say which ledger mapping books them (M6.4b).
     *
     * @return array<string, string>
     */
    private function ledgerScope(object $row): array
    {
        return (string) $row->source === DocumentSource::TokenPackage->value
            ? ['ledger_scope' => TokenPackageEvents::LEDGER_SCOPE]
            : [];
    }

    /**
     * @return object{token_package_id: string, token_product_key: string, token_count: int|string, token_expires_after_days: int|string|null}
     */
    private function tokenLine(string $documentId): object
    {
        /** @var object{token_package_id: string, token_product_key: string, token_count: int|string, token_expires_after_days: int|string|null}|null $line */
        $line = $this->database->connection()->table('billing_document_lines')
            ->where('billing_document_id', $documentId)
            ->where('kind', LineKind::TokenPackage->value)
            ->first(['token_package_id', 'token_product_key', 'token_count', 'token_expires_after_days']);

        return $line ?? throw new InvalidArgumentException("Billing document {$documentId} sells tokens but has no token line.");
    }

    /**
     * A token document is voided, not written off (owner-delegated decision
     * 5.4, `docs/m6-4b-token-afa-terv.md`), and its credit note — limited to
     * the unspent value — is M6.4b PR 6. Until then these refuse rather than
     * booking a token sale as revenue.
     */
    private function refuseOnTokenDocument(object $row, string $what): void
    {
        if ((string) $row->source === DocumentSource::TokenPackage->value) {
            throw new InvalidArgumentException("Billing document {$row->id} sells a token package and cannot be {$what}; void it while unpaid instead.");
        }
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
        return $this->rows->toRef($row);
    }

    private function credits(): Builder
    {
        return $this->database->connection()->table('billing_document_credits');
    }

    private function documents(): Builder
    {
        return $this->database->connection()->table('billing_documents');
    }
}
