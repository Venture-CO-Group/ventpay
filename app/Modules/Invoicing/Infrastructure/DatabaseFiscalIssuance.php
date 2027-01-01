<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Billing\Domain\Documents\SupplyDate;
use App\Modules\Billing\Domain\Documents\TokenPackageEvents;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Application\CorrectFiscalDocument;
use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Contracts\Issuers;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\FiscalExchangeRate;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Invoicing\Domain\IssuanceInFlight;
use App\Modules\Invoicing\Domain\RequestNotBuildable;
use App\Modules\Invoicing\Domain\StornoOrCorrection;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\OutboxLookup;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\RecordedDetermination;
use App\Modules\Tax\Domain\TaxTreatment;
use App\Support\Logging\SafeReason;
use DateTimeInterface;
use Exception;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Asking the provider, and writing down both the question and the answer
 * (specifikáció 13.2).
 *
 * The shape follows from the rule that fiscal issuance must never block
 * payment. Nothing here touches the billing document: a refusal leaves a failed
 * fiscal row and an invoice that is still perfectly payable, and an outage
 * leaves a pending one that the retry picks up. The two lifecycles meet only
 * through the foreign key.
 *
 * Three outcomes, three different next moves, and keeping them apart is most of
 * this class:
 *
 * Issued — the number and the external id are written, and they cannot be
 * absent: the schema refuses an `issued` row without them, because such a row
 * would assert an invoice exists when none does.
 *
 * Unavailable — the document stays `pending` with the SAME idempotency key, so
 * the retry asks the same question. The provider may well have issued it while
 * the connection died, and WHAT STOPS THAT BECOMING A SECOND INVOICE IS THE
 * QUERY-BACK, not the key.
 *
 * That correction is worth stating, because the key looks like it does the
 * job and does not. `szamlaKulsoAzon` is an external identifier the provider
 * stores and can be searched on; it is not an idempotency key there — two
 * documents may carry the same one, and nothing warns. So the key is what
 * makes the QUESTION the same across attempts ("is the document for this
 * reference there?"), and the answer to that question is the protection. The
 * provider's own duplicate guard is the ORDER NUMBER, and only when the
 * account has order-number repetition disabled (HUMAN-QUEUE #3).
 *
 * Rejected — `failed`, and never retried. The provider understood and refused;
 * the same request gets the same answer, and a loop around it is a document
 * that stays unissued while nobody is told. It needs a person, and the error
 * code is what they start from.
 */
final readonly class DatabaseFiscalIssuance implements FiscalIssuance
{
    public function __construct(
        private DatabaseManager $database,
        private Invoicer $invoicer,
        private DocumentArchive $archive,
        private BillingDocuments $documentsRead,
        private Customers $customers,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TaxDeterminations $determinations,
        private Tenants $tenantRecords,
        private Outbox $outbox,
        private TokenPackageDocuments $tokenDocuments,
        private TokenPackages $tokenPackages,
        private Issuers $issuers,
        private FiscalExchangeRates $exchangeRates,
        private OutboxLookup $events,
    ) {}

    public function retainBuyer(string $customerId): void
    {
        $retained = $this->database->connection()->table('fiscal_buyers')->where('customer_id', $customerId)->exists();

        if ($retained) {
            // Taken once, at the forget: the buyer as it stood THEN. An
            // address changed between two invoices is not captured per
            // invoice — HUMAN-QUEUE #77 says so; a snapshot per fiscal
            // document at issuance is the complete answer.
            return;
        }

        $address = $this->customers->billingAddress($customerId);

        if ($address === null || ! $address->isInvoiceable()) {
            // No invoice could ever have been made out to an address that was
            // never complete, so there is nothing a correction would need.
            return;
        }

        $now = Date::now();

        $this->database->connection()->table('fiscal_buyers')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'customer_id' => $customerId,
            'name' => $this->customers->find($customerId)->name,
            'country' => $address->country,
            'postal_code' => (string) $address->postalCode,
            'city' => (string) $address->city,
            'street' => $address->street(),
            'tax_number' => $this->customers->billingTaxIdentity($customerId)?->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'fiscal_buyer.retained',
            resourceType: 'customer',
            resourceId: $customerId,
            actor: $this->actors->actor(),
            // What was done, not what was kept: the snapshot itself is the
            // invoice data, and the audit trail is not a second copy of it.
            changes: [],
        );
    }

    public function issueFor(string $billingDocumentId): string
    {
        $existing = $this->documents()
            ->where('billing_document_id', $billingDocumentId)
            ->where('kind', 'invoice')
            ->first();

        return $this->perform(
            $existing,
            fn (): object => $this->open($billingDocumentId),
            fn (object $row): object => $this->request($billingDocumentId, (string) $row->idempotency_key, $this->statedRate($row)),
            fn (object $request, int $attempt): FiscalDocumentResult => $attempt > 1
                // On a retry, ask before asking again. The previous attempt
                // ended without an answer, and "no answer" covers both "it
                // never arrived" and "the invoice exists" — see
                // Invoicer::findByReference.
                ? $this->invoicer->findByReference($billingDocumentId) ?? $this->invoicer->issue($request)
                : $this->invoicer->issue($request),
        );
    }

    /**
     * A fiscal correction for one credit note (HUMAN-QUEUE #62).
     *
     * The same machinery as issuing, and that is the point of it being shaped
     * this way: the claim, the lease, the attempt counter, the retry after an
     * outage, the "ask before asking again" — a correction is a real, numbered,
     * tax-reported document just as an invoice is, and every reason those exist
     * applies unchanged. Two of them for one credit note is the same failure as
     * two invoices for one supply.
     *
     * What differs is three lines: which row it opens, what it builds, and
     * which method of the provider it calls.
     */
    public function correctFor(string $creditId): string
    {
        $existing = $this->documents()
            ->where('billing_document_credit_id', $creditId)
            ->first();

        return $this->perform(
            $existing,
            fn (): object => $this->openCorrection($creditId),
            // The request's SHAPE follows THE ROW's kind — on the first
            // attempt as well as on a retry, which is what taking the row
            // rather than the key buys.
            //
            // On a retry `openCorrection()` does not run at all, so
            // recomputing here could build a storno for a row the unique index
            // and the idempotency key have already committed to a correction:
            // the provider would receive a storno under a key saying
            // correction. That branch is measured.
            //
            // On the FIRST attempt the two agree, and no test can separate
            // them: both inputs are immutable — the credits table has no
            // UPDATE grant and the document's total is frozen by a trigger —
            // so a mutant that recomputes here stays green, and it is said
            // here rather than dressed up as coverage. What it buys is that
            // the row's kind is the single decision on both branches instead
            // of two that happen to match, and the sentence above is then true
            // rather than nearly true.
            fn (object $row): object => $this->correctionRequest(
                $creditId,
                (string) $row->idempotency_key,
                FiscalDocumentKind::from((string) $row->kind),
                $this->statedRate($row),
            ),
            fn (object $request, int $attempt): FiscalDocumentResult => $attempt > 1
                ? $this->lookUp($request, $this->correctionReference($creditId))
                    ?? $this->retryOrRefuse($request, $existing?->outcome_established_at !== null)
                : $this->askFor($request),
        );
    }

    /**
     * The part issuing and correcting share, which is nearly all of it.
     *
     * @param  object|null  $existing  the row already on file, if any
     * @param  callable(): object  $open  opens a new row when there is none
     * @param  callable(object): object  $build  the provider request, from the ROW —
     *                                           so its shape follows what the row
     *                                           has already committed to
     * @param  callable(object, int): FiscalDocumentResult  $call  asks the provider
     */
    private function perform(?object $existing, callable $open, callable $build, callable $call): string
    {
        if ($existing !== null && (string) $existing->state !== 'pending') {
            // Issued, failed or abandoned: all three are answers, and none of
            // them is a reason to ask again. A failed one needs a person, not
            // another identical request.
            if ((string) $existing->state === 'issued' && $existing->pdf_reference === null) {
                // Except the file. An issued document whose PDF never arrived
                // is the one case worth another try, and it costs a download
                // rather than a second invoice.
                $this->archivePdf((string) $existing->id, (string) $existing->external_id);
            }

            return (string) $existing->id;
        }

        $document = $existing ?? $open();
        $id = (string) $document->id;
        $attempt = (int) $document->attempts + 1;

        // Built BEFORE the claim, because building it can refuse — a customer
        // with no name, an invoice that is not fiscal yet — and a refusal
        // thrown while holding the lease would leave the document claimed by
        // an attempt that never happened. Nothing here talks to the provider.
        //
        // A REFUSAL SPENDS AN ATTEMPT; IT DOES NOT CLOSE THE DOCUMENT. That
        // distinction is the whole of this block, and getting it wrong once
        // was worse than the problem it fixed.
        //
        // The problem: left `pending` with `attempts = 0`, nothing would ever
        // move the row on — the claim never ran, so the counter never moves
        // and the abandonment threshold is never reached. My first fix marked
        // it `failed`, which is FINAL: `perform()` returns early on every
        // non-pending state, and nothing in this system puts a fiscal document
        // back to pending.
        //
        // And the standing example is not permanent at all. A correction needs
        // its invoice to be issued and fiscal — and an invoice that caught one
        // transient timeout is `pending` with a sixty-second backoff. A credit
        // note arriving inside that window would have been closed for ever,
        // one minute before the invoice it was waiting for appeared: a ledger
        // entry that took the VAT back with no fiscal document behind it,
        // permanently. Which is the exact shape HUMAN-QUEUE #62 exists to
        // remove. Both jobs share the `invoicing` queue and four workers, so
        // the ordering is not even unlikely.
        //
        // So this behaves like the outage arm below, because it is the same
        // kind of event: our side was not ready. The attempt is counted, the
        // failure is recorded where a tax dispute can read it, and the row
        // stays retryable until the ordinary ceiling abandons it loudly.
        try {
            $request = $build($document);
        } catch (Exception $e) {
            // `Exception`, not `Throwable`. A `ValueError` from a status the
            // enum does not know, or a `TypeError`, is a programming fault or
            // a schema that has drifted — those should come out loudly on the
            // first run, not repeat quietly eight times and end as an
            // abandoned document nobody can explain.
            //
            // THE CLAIM FIRST, then the record. Every other `recordAttempt()`
            // in this class runs after `claim()`, and the claim is what makes
            // an attempt number exclusive: `fiscal_document_attempts` is
            // unique on (document, attempt), so two workers on one pending row
            // both computing attempt N would have the loser hit a unique
            // violation INSIDE this catch — replacing the real error with a
            // raw QueryException, which is exactly the shape removed two
            // rounds ago.
            $exhausted = $attempt >= (int) Config::get('ventpay.invoicing.max_attempts', 8);

            $taken = $this->documents()
                ->where('id', $id)
                ->where('state', 'pending')
                ->where('attempts', (int) $document->attempts)
                ->update([
                    // `last_error_code` on a `pending` row now means "the last
                    // attempt failed", not "this is closed". `recordIssued()`
                    // clears it on success, so it heals itself.
                    'state' => $exhausted ? 'abandoned' : 'pending',
                    'attempts' => $attempt,
                    'last_error_code' => 'request_not_buildable',
                    'updated_at' => Date::now(),
                ]) === 1;

            if ($taken) {
                $this->recordAttempt(
                    $id,
                    $attempt,
                    // The digest of a request that does not exist. The column
                    // is a sha256 by constraint, so it has to BE one, and the
                    // empty string's hash says "there was no payload" without
                    // ever colliding with a real request's digest.
                    hash('sha256', ''),
                    'unknown',
                    'request_not_buildable',
                    // Only a DELIBERATE refusal's words are kept. Those were
                    // written to be read and name the missing precondition;
                    // anything else could be a QueryException, whose message
                    // is the statement with its bindings — a buyer's name in a
                    // table that stands for eight years.
                    //
                    // The contracts' `InvalidArgumentException` counts as
                    // deliberate: by convention in this repository those carry
                    // an id and a sentence and never a person's details, and
                    // they are the likeliest real cause here — a credit note
                    // or a document not visible yet. Reducing them to a class
                    // name would cost the trail its most useful line for
                    // nothing.
                    $e instanceof RequestNotBuildable || $e instanceof InvalidArgumentException
                        ? $e->getMessage()
                        : $e::class,
                );
            }

            if ($exhausted && $taken) {
                Log::error('A fiscal document was abandoned because its request could never be built.', [
                    'fiscal_document_id' => $id,
                    'billing_document_id' => (string) $document->billing_document_id,
                    'billing_document_credit_id' => $document->billing_document_credit_id,
                    'kind' => (string) $document->kind,
                    'attempts' => $attempt,
                ]);
            }

            throw $e;
        }

        // WHAT VENTPAY ITSELF ASKED FOR, before anything is sent — the source
        // of truth for HUMAN-QUEUE #62 (c). Written here rather than only at
        // `open()`/`openCorrection()`, because the row exists before its
        // amounts do: they live on the REQUEST, and building it is the
        // earliest point in this method they can be read. And written on
        // EVERY attempt rather than once, which is what makes it correct on a
        // retry too — the figures come from a frozen billing document or a
        // frozen credit note, so recomputing them is idempotent, and a row
        // whose very first attempt happened to fail before reaching here
        // still ends up with an expected total once a later attempt succeeds.
        // A storno carries no amounts at all (it says the supply never
        // happened, not that it happened for a different figure), so nothing
        // is written for one.
        if ($request instanceof IssueInvoiceRequest || $request instanceof CorrectionRequest) {
            $this->recordExpectedAmounts($id, $request->amounts, $request->exchangeRate);
        }

        $digest = $this->digest($request);

        // Resolved BEFORE the claim and the provider call: a configuration
        // error here must never leave a document issued at the provider that
        // this side could not record. It throws like any other unbuildable
        // request — nothing was sent, the row is still retryable.
        $issuerName = $this->issuers->current()->name;

        if (! $this->claim($id, (int) $document->attempts, $attempt)) {
            // Somebody else took this attempt. Two callers reaching here at
            // once is the ordinary case — a duplicated event, a hand-started
            // job racing a queued one — and both asking the provider is two
            // real invoices for one supply. The unique index behind this only
            // fires AFTER the second call, which makes it a report, not a
            // guard.
            //
            // Raised rather than returned: a silent return reads as success to
            // the queue, and the work would be marked done while the other
            // attempt may have died holding its lease. Raised, this is one
            // more retry, and by then either the document is issued or the
            // lease has expired.
            throw IssuanceInFlight::forDocument($id);
        }

        try {
            $result = $call($request, $attempt);
        } catch (InvoicerUnavailable $e) {
            $this->recordAttempt($id, $attempt, $digest, 'unknown', null, SafeReason::of($e));

            $exhausted = $attempt >= (int) Config::get('ventpay.invoicing.max_attempts', 8);

            $this->documents()->where('id', $id)->update([
                // Pending while there are attempts left — the same key goes out
                // next time, which is what makes asking again safe. Past the
                // threshold it is abandoned rather than left pending for ever:
                // a week-old pending row looks exactly like a minute-old one,
                // and a supply with no document that nobody is told about is
                // the worst of the available failures.
                'state' => $exhausted ? 'abandoned' : 'pending',
                'attempts' => $attempt,
                // Released, so the next retry does not have to wait out the
                // lease: this attempt is over, and the queue's own backoff is
                // what spaces the next one.
                'claimed_at' => null,
                'updated_at' => Date::now(),
            ]);

            if ($exhausted) {
                Log::error('A fiscal document was abandoned after repeated failures.', [
                    'fiscal_document_id' => $id,
                    // The billing document, under the name it has always had:
                    // an alert or a dashboard built on this key must not go
                    // quiet because a refactor renamed it. What a correction
                    // adds is the credit note beside it, not instead of it.
                    'billing_document_id' => (string) $document->billing_document_id,
                    'billing_document_credit_id' => $document->billing_document_credit_id,
                    'kind' => (string) $document->kind,
                    'attempts' => $attempt,
                ]);

                // Given up on, so nothing is left to retry: the caller —
                // the queue — has to succeed, or an abandoned document turns
                // into a failed job as well.
                return $id;
            }

            // Back to the queue. Swallowing this was the whole bug: the job
            // returned successfully, the queue considered the work done, and
            // the row sat pending for ever while `tries`, `backoff()` and the
            // whole RetrySchedule were code nobody ran.
            throw $e;
        } catch (InvoicerRejected $e) {
            $this->recordAttempt($id, $attempt, $digest, 'failed', $e->errorCode, SafeReason::of($e));
            $this->documents()->where('id', $id)->update([
                'state' => 'failed',
                'last_error_code' => $e->errorCode,
                'attempts' => $attempt,
                'updated_at' => Date::now(),
            ]);

            return $id;
        } catch (RequestNotBuildable $e) {
            // A request the adapter refuses to build — a configured language
            // its provider's schema does not name, say. The BUILD path already
            // handles this class properly; it can also surface from inside the
            // call, because some of what makes a request unbuildable is only
            // known to the adapter, which sees it while writing the body.
            //
            // Recorded the same way, rather than falling into the `Throwable`
            // arm below: that one releases and rethrows, which leaves a row
            // `pending` with no attempt written, no error code, and no ceiling
            // — the count climbing past the maximum while the only trace is a
            // `failed_jobs` row. A misconfiguration should be as readable as a
            // refusal, and stop as loudly.
            $exhausted = $attempt >= (int) Config::get('ventpay.invoicing.max_attempts', 8);

            // `unknown`, the same word the build path uses for this same
            // event. Two names for one thing would split any query written
            // over this table, and this table is the eight-year trail.
            $this->recordAttempt($id, $attempt, $digest, 'unknown', 'request_not_buildable', SafeReason::of($e));

            $this->documents()->where('id', $id)->update([
                'state' => $exhausted ? 'abandoned' : 'pending',
                'last_error_code' => 'request_not_buildable',
                'attempts' => $attempt,
                'claimed_at' => null,
                // Given back, not spent. The person who established what the
                // provider holds established a FACT, and a request we refused
                // to build never reached the provider — so nothing about that
                // fact has changed, and making them go and look again would be
                // charging them for our own misconfiguration.
                'outcome_established_at' => $document->outcome_established_at,
                'updated_at' => Date::now(),
            ]);

            if ($exhausted) {
                // OUT LOUD. The comment above promises this stops as loudly
                // as a refusal, and without this line it did not: a mistyped
                // `SZAMLAZZ_LANGUAGE` would abandon the document in silence
                // after eight attempts, its only trace a code on a row nobody
                // reads until they go looking. The other two exhaustion paths
                // log; so does this one, under the same keys, so one alert
                // covers all three.
                Log::error('A fiscal document was abandoned because its request could never be built.', [
                    'fiscal_document_id' => $id,
                    'billing_document_id' => (string) $document->billing_document_id,
                    'billing_document_credit_id' => $document->billing_document_credit_id,
                    'kind' => (string) $document->kind,
                    'attempts' => $attempt,
                ]);
            }

            throw $e;
        } catch (Throwable $e) {
            // Neither an outage nor a refusal: a bug, a misconfiguration, a
            // currency the registry does not know. The document has to come
            // out of this reachable — a lease left behind on a `pending` row
            // is a document nobody can pick up again, and that is the silent
            // stall the retry exists to prevent.
            $this->release($id, $document->outcome_established_at);

            throw $e;
        }

        $this->recordIssued($id, $attempt, $digest, $result, $request, $issuerName);

        // After the document is recorded, and unable to unmake it. See
        // archivePdf(): by this point the invoice exists at the provider and
        // has a serial number, and nothing about a file download may put that
        // in doubt.
        $this->archivePdf($id, $result->externalId);

        return $id;
    }

    public function reopen(string $fiscalDocumentId, string $reason, string $operator): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Reopening a fiscal document needs a reason.');
        }

        if (trim($operator) === '') {
            // A console run has no signed-in member, so the audit actor is the
            // system. Without a stated name the trail would say why a document
            // was reopened and not who established that it was safe.
            throw new InvalidArgumentException('Reopening a fiscal document needs the name of the person deciding.');
        }

        $row = $this->documents()->where('id', $fiscalDocumentId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No fiscal document {$fiscalDocumentId} in this tenant.");
        }

        $state = (string) $row->state;

        if ($state === 'issued') {
            // There is a real, numbered document. Reopening would ask the
            // provider for a second one, which is the failure every guard in
            // this class exists to prevent.
            throw new InvalidArgumentException(
                "Fiscal document {$fiscalDocumentId} is issued; there is nothing to ask for again."
            );
        }

        if ((string) $row->kind !== 'invoice' && $row->billing_document_credit_id === null) {
            // A proforma or a receipt: nothing in this system issues one, so
            // there is no job to start — and saying so BEFORE anything is
            // written is the point. The first version audited the reopening
            // and moved the row to `pending` and only then raised, leaving the
            // operator an error message after an operation that had half
            // happened, with no transaction to roll it back. This class says
            // the rule elsewhere in its own words: built before the claim,
            // because building it can refuse.
            // Not "nothing issues a storno" — the system does, from a full
            // credit note. This row has no credit note behind it, so there is
            // no job that would know what to ask for.
            throw new InvalidArgumentException(sprintf(
                'Fiscal document %s is a %s with no credit note behind it, so there is no work to restart.',
                $fiscalDocumentId,
                (string) $row->kind,
            ));
        }

        // Not an error when it is already pending — an operator working a list
        // of stuck documents should not have to check first — but it is not
        // NOTHING either: a person ran a deliberate command with a reason and
        // a name, and the trail records that they did, with `was` saying the
        // row had not moved. The absence of a trace is the defect this whole
        // family of commands exists to avoid.
        $this->audit->record(
            action: 'fiscal_document.reopened',
            resourceType: 'fiscal_document',
            resourceId: $fiscalDocumentId,
            actor: $this->actors->actor(),
            changes: [
                'reason' => $reason,
                // Stated, not authenticated — the same distinction the VAT
                // reversal draws, and for the same reason.
                'stated_operator' => $operator,
                'was' => $state,
                'last_error_code' => $row->last_error_code,
                // Kept, deliberately: how many times the provider was asked is
                // a fact about this document, and reopening does not unmake it.
                'attempts' => (int) $row->attempts,
                // Named, because on a storno this is the heaviest part of the
                // operation: one send is authorised on the strength of what
                // this person says they checked. The reason carries the words;
                // this carries the fact, where a report can filter on it.
                'outcome_established' => $state !== 'pending',
            ],
        );

        if ($state !== 'pending') {
            $this->documents()
                ->where('id', $fiscalDocumentId)
                ->whereIn('state', ['failed', 'abandoned'])
                ->update([
                    'state' => 'pending',
                    'claimed_at' => null,
                    // What the operator contributed, and the only thing that
                    // makes a reopened storno any different from the attempt
                    // before it: they went and looked.
                    'outcome_established_at' => Date::now(),
                    // A SEPARATE moment from the one above, on purpose:
                    // `outcome_established_at` is spent by the very next
                    // `claim()` — it authorises exactly one send — so the
                    // first failed retry after this reopening would already
                    // read null there, and `stuck()`'s age calculation would
                    // have nothing to tell it this row is fresh. This column
                    // is never cleared by `claim()` or `release()`, so it
                    // keeps saying "reopened just now" for as long as that is
                    // still true.
                    //
                    // `greatest(now(), created_at)`, computed by Postgres in
                    // this one statement, not PHP's `Date::now()` (PR #91
                    // review NIT): `created_at` was written by whichever app
                    // host handled the ORIGINAL request, this update by
                    // whichever handles THIS one, and the
                    // `fiscal_documents_reopened_after_created` CHECK below
                    // compares the two directly. Two PHP clocks a few hundred
                    // milliseconds apart is enough to fail it on a document
                    // reopened moments after it was created — `greatest()`
                    // against the row's OWN `created_at` cannot ever produce
                    // a value the CHECK would refuse, on any host, any drift.
                    'reopened_at' => $this->database->connection()->raw('greatest(now(), created_at)'),
                    'updated_at' => Date::now(),
                ]);
        }

        // AND THE WORK IS STARTED. Without this the row goes back to `pending`
        // and nothing ever picks it up: the two jobs are dispatched from one
        // place each — the outbox listeners on `billing_document.finalized`
        // and `.credited` — and neither event fires again. The operator would
        // have done the checking the command demands, seen it report success,
        // and left a document that never moves.
        //
        // That was worth catching twice over, because the previous round's
        // blocker was closed by citing this command's existence.
        //
        // Both jobs are `ShouldBeUnique` and both are harmless if they run
        // twice: `perform()` returns early on a document that is no longer
        // pending, and `claim()` decides between two live attempts. The job
        // brings its own `tries`, so a document reopened at its ceiling gets a
        // fresh run of attempts from the QUEUE while the row's own counter
        // keeps counting up from where it was — the row is what abandons it,
        // and it abandons on the next failure.
        $tenantId = $this->tenants->id();

        if ((string) $row->kind === 'invoice') {
            IssueFiscalDocument::dispatch($tenantId, (string) $row->billing_document_id, $this->tenants->mode());

            return;
        }

        CorrectFiscalDocument::dispatch($tenantId, (string) $row->billing_document_credit_id, $this->tenants->mode());
    }

    /**
     * Take this attempt, or find that somebody else has.
     *
     * A conditional UPDATE, in the shape the outbox relay uses: the attempt
     * counter is both the claim and the record of it. Postgres serialises the
     * two writers on the row, so exactly one of them sees a changed row and
     * exactly one of them calls the provider.
     *
     * The counter moves BEFORE the call rather than after, which is also the
     * truer reading of it: it says how many times this document has been asked
     * for, and a request that was sent and never answered was still asked.
     */
    private function claim(string $id, int $from, int $to): bool
    {
        $now = Date::now();
        $lease = $now->copy()->subSeconds((int) Config::get('ventpay.invoicing.claim_lease_seconds', 120));

        return $this->documents()
            ->where('id', $id)
            ->where('state', 'pending')
            ->where('attempts', $from)
            // The lease. Without it the counter alone only ORDERS two callers
            // — the second one reads the incremented value and takes the next
            // attempt while the first is still waiting on the provider, which
            // is two requests in flight for one supply.
            ->where(fn (Builder $query) => $query
                ->whereNull('claimed_at')
                ->orWhere('claimed_at', '<=', $lease))
            ->update([
                'attempts' => $to,
                'claimed_at' => $now,
                // SPENT. What a person established was true when they looked;
                // once we have asked the provider again it is unknown once
                // more, and a standing permission to re-send a storno is the
                // thing this whole path exists to prevent.
                'outcome_established_at' => null,
                'updated_at' => $now,
            ]) === 1;
    }

    /**
     * Give the attempt back without counting it as finished.
     *
     * The counter stays where it is: the request was never sent, so this is
     * not an attempt at the provider — and moving it would spend one of the
     * document's chances on a bug of ours.
     *
     * AND THE HUMAN FINDING GOES BACK TOO. `claim()` clears
     * `outcome_established_at` deliberately: it authorises exactly one send,
     * because after we have asked once the state is unknown again. But if
     * nothing was ever asked — anything at all throwing between the claim and
     * the provider — then what a person went and established is still true,
     * and spending it here means they have to go and look a second time to
     * learn the same thing. It was our fault, not theirs.
     *
     * @param  string|null  $established  what the row held before the claim
     */
    private function release(string $id, ?string $established = null): void
    {
        $this->documents()
            ->where('id', $id)
            ->whereNotNull('claimed_at')
            ->update([
                'claimed_at' => null,
                'outcome_established_at' => $established,
                'updated_at' => Date::now(),
            ]);
    }

    /**
     * A retry after an outcome nobody could establish — and the storno's
     * answer to it is NO.
     *
     * The query-back above is what makes retrying safe: it asks whether the
     * document already exists before asking for it again. For a correction
     * that holds, because the correction's body carries our reference and the
     * provider can be searched on it.
     *
     * A STORNO NOW HAS A NAME TO BE FOUND BY — `szamlaKulsoAzon`, which
     * `findByExternalKey()` searches — so the query-back above is no longer
     * blind to it. What is still open is the sandbox confirmation that the
     * provider matches a storno on that field (HUMAN-QUEUE #3 (iii)), and
     * until that answer arrives an unresolved outcome stays a refusal: "I
     * cannot tell" and "nothing happened" are two different answers, and
     * believing the second at a storno is an irreversible document.
     *
     * (What follows was written before the schema was read; it names the old
     * reason, which is no longer the reason.) Its body now carries the same
     * reference and key, but whether `xmlszamlast` accepts either is exactly
     * what HUMAN-QUEUE #3 has not answered — and a query-back that silently
     * finds nothing turns into "ask again", which on this path means
     * cancelling an invoice that may already be cancelled. A second storno is
     * either a rejection we never retry (leaving a row that says no storno
     * exists while the invoice is void at the tax authority) or a second
     * numbered, reported document. Neither is recoverable from here.
     *
     * So it refuses, and a person picks it up. "I cannot tell you" is not
     * "nothing happened" — the same answer this system gives an unknown
     * payment, one module over.
     */
    private function retryOrRefuse(
        CorrectionRequest|StornoRequest $request,
        bool $outcomeEstablished,
    ): FiscalDocumentResult {
        if ($request instanceof StornoRequest && ! $outcomeEstablished) {
            // `InvoicerRejected` rather than `InvoicerUnavailable`, and the
            // difference is the whole point: unavailable means retry, refused
            // means a person. The row lands in `failed` with this code, which
            // is what a report of stuck documents reads — and
            // `ventpay:reopen-fiscal-document` is the way back once somebody
            // has looked.
            throw InvoicerRejected::withheld(
                'storno_outcome_unknown',
                'A storno was sent and no answer came back, so we stopped rather than risk cancelling the '
                .'same invoice twice. Nothing was refused by the provider. Check at the provider whether a '
                .'storno exists for this invoice, then reopen this document with ventpay:reopen-fiscal-document.'
            );
        }

        // A PERSON HAS LOOKED, and said the provider has nothing. That is a
        // fact this system could not obtain for itself, and it authorises one
        // send — the claim clears the flag, so the next attempt is back to
        // refusing. Without it the reopening this refusal RECOMMENDS was
        // useless: the reopened attempt is always at least the second, always
        // takes the query-back, always finds the nothing the operator had just
        // confirmed, and refuses again with the same code. A loop whose only
        // exit was the abandonment ceiling.
        return $this->askFor($request);
    }

    /**
     * Whichever document the kind decided on. One line, so the decision stays
     * where the row's own `kind` put it rather than being re-made here.
     */
    private function askFor(CorrectionRequest|StornoRequest $request): FiscalDocumentResult
    {
        return $request instanceof StornoRequest
            ? $this->invoicer->storno($request)
            : $this->invoicer->correct($request);
    }

    /**
     * The query-back, on the name THIS kind of document actually carries.
     *
     * One reference, two fields. A correction goes out with our reference in
     * `rendelesSzam`; a storno's schema has no such element, and its only
     * self-given name is the external identifier in the settings block. Both
     * hold the same string — `credit:<uuid>` — so what differs is purely
     * which field the provider is asked to match it against.
     *
     * Asking the wrong one is not a harmless miss. The answer comes back
     * empty, empty reads as "it never happened", and at a storno that
     * conclusion sends a second cancellation to a real numbered invoice. The
     * refusal downstream was catching it — but it was refusing every timed-out
     * storno, including the ones the provider could have confirmed in a
     * single question, and each of those cost a person an afternoon in
     * somebody else's admin screen.
     *
     * Keyed off the request's own class, like `askFor` beside it, so the row's
     * kind stays the single decision rather than a second one made here.
     */
    private function lookUp(CorrectionRequest|StornoRequest $request, string $reference): ?FiscalDocumentResult
    {
        if (! $request instanceof StornoRequest) {
            return $this->invoicer->findByReference($reference);
        }

        $found = $this->invoicer->findByExternalKey($reference);

        // AND IT HAS TO BE A CANCELLATION. A lookup answers with the most
        // recent document holding the identifier, and an identifier can end
        // up on both an invoice and the storno of it. Accepting whatever came
        // back would let the invoice itself answer "your cancellation was
        // issued" — the invoice stays live at the provider while the ledger
        // and the credit note say it was cancelled, and nothing ever
        // disagrees out loud.
        //
        // An answer that does not say what it is counts as not confirmed, and
        // not confirmed falls through to the refusal below: a person goes and
        // looks, which is what happened before this lookup existed. That is
        // the cost of the strict reading and it is the right way round —
        // the alternative is a cancellation nobody can find.
        $type = Config::get('ventpay.invoicing.szamlazz.storno_type', 'SS');

        return $found !== null && $found->providerType === $type ? $found : null;
    }

    /**
     * Our own name for a credit note's fiscal document, as the provider will
     * know it.
     *
     * The credit note's id rather than the billing document's: `rendelesSzam`
     * is what `findByReference` searches on, and two corrections of one
     * document sharing a reference would make the query-back answer with
     * whichever came first — the query-back saying "already issued" about the
     * wrong document.
     */
    private function correctionReference(string $creditId): string
    {
        return 'credit:'.$creditId;
    }

    private function openCorrection(string $creditId): object
    {
        $credit = $this->documentsRead->creditNote($creditId);
        $kind = $this->kindForCredit($creditId);

        if ($kind === FiscalDocumentKind::Storno && $this->documents()
            ->where('billing_document_id', $credit->billingDocumentId)
            ->where('kind', 'storno')
            ->exists()) {
            // Said here rather than left to the unique index. The index would
            // refuse it too — and arrive at the queue as a raw QueryException
            // whose class is all the failure log keeps, eight retries and a
            // dead letter later, with nothing saying that the invoice was
            // already cancelled.
            //
            // A check-then-insert, so two callers can still race past it. That
            // is deliberate: this guard exists to make the ORDINARY case
            // readable, and the unique index is what makes the rare one safe.
            // Moving the guarantee here would mean a lock held across a
            // provider round trip.
            throw RequestNotBuildable::because(sprintf(
                'Billing document %s has already been stornoed; a second full credit note has nothing left to cancel.',
                $credit->billingDocumentId,
            ));
        }

        $account = $this->database->connection()
            ->table('invoicer_accounts')
            ->where('active', true)
            // The bound world's account (ADR 0004 §11): not filtered by a
            // policy, because the connector screen lists both.
            ->where('livemode', $this->tenants->mode()->isLive())
            ->first();

        $this->assertIssuesThrough($account);

        if ($account === null) {
            throw new RuntimeException(
                'No active invoicer account is configured for this tenant; nothing can be issued.'
            );
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->documents()->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'billing_document_id' => $credit->billingDocumentId,
            'billing_document_credit_id' => $creditId,
            'invoicer_account_id' => (string) $account->id,
            'kind' => $kind->value,
            'state' => 'pending',
            // From the CREDIT NOTE, not the document: a second credit note is
            // a second correction, and a key derived from the document would
            // make the provider treat the two as one. The kind is in it too,
            // so a storno and a correction can never collide on one key.
            'idempotency_key' => 'fiscal:'.$kind->value.':'.$creditId,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /** @var object $row */
        $row = $this->documents()->where('id', $id)->first();

        return $row;
    }

    private function correctionRequest(
        string $creditId,
        string $idempotencyKey,
        FiscalDocumentKind $kind,
        ?string $statedRate,
    ): CorrectionRequest|StornoRequest {
        $credit = $this->documentsRead->creditNote($creditId);
        $document = $this->documentsRead->find($credit->billingDocumentId);
        $customer = $this->customers->find($document->customerId);

        $invoice = $this->documents()
            ->where('billing_document_id', $credit->billingDocumentId)
            ->where('kind', 'invoice')
            ->where('state', 'issued')
            // FISCAL, and this column exists for exactly this reader. A null
            // driver's `NULL-INV-…` number is `issued` too, and the migration
            // that added `is_fiscal` says why: *without the column every later
            // reader sees `issued` and believes it*. Sent to a live provider
            // as the number being corrected, it is rejected — and a rejection
            // is never retried, so the ledger would keep a VAT reversal with
            // no document behind it, permanently.
            ->where('is_fiscal', true)
            ->first();

        if ($invoice === null || $invoice->number === null) {
            // A correction has to say WHAT it corrects, and the provider's
            // answer is the only place that number exists — the sixth
            // prohibition means we never made one up. Without it there is no
            // honest document to send, and refusing here is what keeps the
            // credit note's ledger entry from being backed by a fiscal
            // document that names nothing.
            throw RequestNotBuildable::because(sprintf(
                'Billing document %s has no issued fiscal invoice, so there is nothing for a correction to correct.',
                $credit->billingDocumentId,
            ));
        }

        if ($kind === FiscalDocumentKind::Storno) {
            // The whole invoice comes back. A storno needs nothing but the
            // number it cancels — it makes no claim about amounts, because it
            // says the supply did not happen at all.
            return new StornoRequest(
                number: (string) $invoice->number,
                reason: $credit->reason,
                documentReference: $this->correctionReference($creditId),
                idempotencyKey: $idempotencyKey,
            );
        }

        return new CorrectionRequest(
            number: (string) $invoice->number,
            reason: $credit->reason,
            // POSITIVE, and with its net and VAT stated. The provider derives
            // nothing — *"Számlázz.hu does not calculate amounts from item
            // data"* — which is what settles HUMAN-QUEUE #62 (c): the
            // apportioned VAT no rate could reproduce is simply the figure we
            // send, so the return built from the documents and the books
            // built from the ledger say the same number.
            amounts: new FiscalAmounts(
                net: $credit->amount->minus($credit->tax),
                vat: $credit->tax,
                gross: $credit->amount,
                rate: $this->rateFor($credit->billingDocumentId),
            ),
            buyer: $this->party($customer->name, $document->customerId, $credit->billingDocumentId),
            // The ORIGINAL supply's date, not today. A correction belongs to
            // the period the supply did; dating it to the day somebody
            // noticed would move it into a month that has nothing to do
            // with it.
            fulfilmentDate: $this->supplyDate($document),
            dueDate: $this->dueDate($this->supplyDate($document)),
            paymentMethod: (string) Config::get('ventpay.invoicing.szamlazz.payment_method', 'Bankkártya'),
            language: (string) Config::get('ventpay.invoicing.szamlazz.language', 'hu'),
            documentReference: $this->correctionReference($creditId),
            idempotencyKey: $idempotencyKey,
            taxReference: $this->taxNote($credit->billingDocumentId),
            outsideHungarianVat: $this->outsideHungarianVat($credit->billingDocumentId),
            // The credit note's own day, as the ledger converts it (#70 b).
            exchangeRate: $this->exchangeRates->for($credit->tax, $this->tenantDay($credit->issuedAt), $statedRate, [
                TokenPackageEvents::idFor('token_package.credited', $creditId),
                ...$this->events->idsFor('billing_document.credited', 'credit_id', $creditId),
            ]),
        );
    }

    private function tenantDay(DateTimeInterface $moment): string
    {
        return Carbon::instance($moment)->setTimezone($this->tenantRecords->timezone())->toDateString();
    }

    private function statedRate(object $row): ?string
    {
        return $row->fx_rate_id === null ? null : (string) $row->fx_rate_id;
    }

    /**
     * Which document a credit note takes — the one decision this module must
     * not make by eye.
     *
     * Specifikáció 13.3 and `.claude/rules/invoicing.md` both say it in one
     * line: a refund of the WHOLE amount is a storno, anything less is a
     * correction. They are legally different statements — a storno says the
     * transaction did not happen, a correction says it happened differently —
     * and `StornoOrCorrection` exists so the choice lives in one tested place.
     *
     * The first version of this method did not ask. Every credit note, whole
     * or partial, produced a corrective invoice, and a full refund would have
     * gone out as a numbered, tax-reported document making the wrong claim —
     * with `StornoOrCorrection` sitting in the repository with no production
     * caller at all, and `storno()` dead beside it. The second reviewer found
     * it against the adapter's own comment, which promised that this choice
     * "is made before this, in StornoOrCorrection, and never by eye here".
     *
     * PER CREDIT NOTE, not per document: two partial credit notes that happen
     * to add up to the total are two corrections, because neither of them on
     * its own says the sale did not happen.
     */
    private function kindForCredit(string $creditId): FiscalDocumentKind
    {
        $credit = $this->documentsRead->creditNote($creditId);

        return StornoOrCorrection::forRefund(
            $this->documentsRead->find($credit->billingDocumentId)->total,
            $credit->amount,
        );
    }

    private function open(string $billingDocumentId): object
    {
        $account = $this->database->connection()
            ->table('invoicer_accounts')
            ->where('active', true)
            // The bound world's account (ADR 0004 §11): not filtered by a
            // policy, because the connector screen lists both.
            ->where('livemode', $this->tenants->mode()->isLive())
            ->first();

        $this->assertIssuesThrough($account);

        if ($account === null) {
            // Not a silent skip. Without an account there is no provider and no
            // serial number range, and a supply that quietly goes uninvoiced is
            // worse than one that stops and says so.
            throw new RuntimeException(
                'No active invoicer account is configured for this tenant; nothing can be issued.'
            );
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->documents()->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'billing_document_id' => $billingDocumentId,
            'invoicer_account_id' => (string) $account->id,
            'kind' => 'invoice',
            'state' => 'pending',
            // Derived from the document, never random: a repeated job has to
            // send the same key, or the query-back after an outage searches
            // for something the first attempt never wrote. The key does not
            // make the provider refuse a duplicate — it makes the question
            // askable. See the class docblock.
            'idempotency_key' => 'fiscal:invoice:'.$billingDocumentId,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (object) $this->documents()->where('id', $id)->first();
    }

    private function request(string $billingDocumentId, string $idempotencyKey, ?string $statedRate): IssueInvoiceRequest
    {
        // Through the other modules' contracts, not their tables. The contract
        // test caught this reading `billing_documents` and `customers`
        // directly — which works, and is exactly the boundary crossing the
        // third rule of CLAUDE.md forbids: the day Billing changes a column,
        // Invoicing breaks with no import anybody could have grepped for.
        $document = $this->documentsRead->find($billingDocumentId);
        $customer = $this->customers->find($document->customerId);

        if (trim($customer->name) === '') {
            // Refused here rather than sent empty. An invoice with no buyer is
            // rejected by the provider, and a rejection is never retried — so
            // the document would sit failed with an error code pointing at
            // them instead of at us.
            throw RequestNotBuildable::because(
                "The customer on billing document {$billingDocumentId} has no name; an invoice needs a buyer."
            );
        }

        return new IssueInvoiceRequest(
            documentReference: $billingDocumentId,
            buyer: $this->party($customer->name, $document->customerId, $billingDocumentId),
            // The document's TOTAL, deliberately, not what is still
            // outstanding: an invoice states what was invoiced. A credit note
            // is corrected by a fiscal credit note of its own, never by
            // issuing the original for a smaller figure.
            amounts: new FiscalAmounts(
                net: $document->total->minus($document->tax),
                vat: $document->tax,
                gross: $document->total,
                rate: $this->rateFor($billingDocumentId),
            ),
            // The period's last day, not today: a document finalised in
            // August for a July period was supplied in July, and the
            // fulfilment date is a tax statement. In advance, the day it was
            // raised (#119 (d)) — `SupplyDate` says which.
            fulfilmentDate: $this->supplyDate($document),
            dueDate: $this->dueDate($this->supplyDate($document)),
            paymentMethod: (string) Config::get('ventpay.invoicing.szamlazz.payment_method', 'Bankkártya'),
            language: (string) Config::get('ventpay.invoicing.szamlazz.language', 'hu'),
            idempotencyKey: $idempotencyKey,
            taxReference: $this->taxNote($billingDocumentId),
            outsideHungarianVat: $this->outsideHungarianVat($billingDocumentId),
            lineDescription: $document->sellsTokens() ? $this->packageName($billingDocumentId) : null,
            remark: $document->sellsTokens() ? $this->voucherNote() : null,
            // The rate the ledger booked the sale at, or will.
            exchangeRate: $this->exchangeRates->for($document->tax, $this->tenantDay($document->finalizedAt ?? $document->raisedAt ?? Date::now()), $statedRate, [
                FinalizedEvent::idFor($billingDocumentId),
                TokenPackageEvents::idFor('token_package.purchased', $billingDocumentId),
            ]),
        );
    }

    /**
     * What a token package's invoice line is called: the package's own name
     * (HUMAN-QUEUE #84, owner decision 2026-10-15) — "WhatsApp értesítés S
     * csomag", not "Szolgáltatás". Frozen once the package is published, so
     * the name read now is the name it was sold under.
     */
    private function packageName(string $billingDocumentId): string
    {
        $sale = $this->tokenDocuments->sale($billingDocumentId)
            ?? throw RequestNotBuildable::because("Billing document {$billingDocumentId} sells tokens but records no sale.");

        return $this->tokenPackages->package($sale->packageId)->name;
    }

    private function voucherNote(): ?string
    {
        $note = Config::get('ventpay.invoicing.szamlazz.voucher_note');

        return is_string($note) && trim($note) !== '' ? $note : null;
    }

    /**
     * The buyer, complete enough for a fiscal document.
     *
     * Refused HERE, before anything is sent, when it is not. The provider's
     * schema makes the postcode, the city and the street required, and a
     * rejection is never retried: a document missing an address would fail
     * permanently with an error code pointing at the customer instead of at
     * the fact that nobody had recorded where they are.
     */
    private function party(string $name, string $customerId, string $billingDocumentId): FiscalParty
    {
        if ($this->customers->isForgotten($customerId)) {
            // The live record is gone on the person's request; the invoice's
            // buyer was kept for exactly this — a correction years later.
            $buyer = $this->database->connection()->table('fiscal_buyers')->where('customer_id', $customerId)->first();

            if ($buyer === null) {
                throw RequestNotBuildable::because(
                    "The customer on billing document {$billingDocumentId} was forgotten and no buyer was retained."
                );
            }

            return new FiscalParty(
                name: (string) $buyer->name,
                postalCode: (string) $buyer->postal_code,
                city: (string) $buyer->city,
                street: (string) $buyer->street,
                country: (string) $buyer->country,
            );
        }

        if (trim($name) === '') {
            throw RequestNotBuildable::because(
                "The customer on billing document {$billingDocumentId} has no name; an invoice needs a buyer."
            );
        }

        $address = $this->customers->billingAddress($customerId);

        if ($address === null || ! $address->isInvoiceable()) {
            throw RequestNotBuildable::because(sprintf(
                'The customer on billing document %s has no complete billing address; a fiscal document '
                .'needs a postcode, a city and a street.',
                $billingDocumentId,
            ));
        }

        return new FiscalParty(
            name: $name,
            postalCode: (string) $address->postalCode,
            city: (string) $address->city,
            street: $address->street(),
            country: $address->country,
            taxNumber: $this->buyerTaxNumber($customerId, 'tax_number'),
            euVatNumber: $this->buyerTaxNumber($customerId, 'eu_vat'),
        );
    }

    /**
     * The buyer's tax number as the invoice states it (HUMAN-QUEUE #119 (b)).
     *
     * The provider's `adoszam` is a Hungarian adószám for a Hungarian buyer;
     * a buyer elsewhere in the Union is named by its community VAT number. A
     * Hungarian buyer known only by its community number gets none rather
     * than a number in the wrong field — the invoice is still valid, and the
     * adószám is what the checkout asks for.
     */
    /**
     * One of the buyer's two numbers (#78, #119): `tax_number` is a Hungarian
     * buyer's domestic number, `eu_vat` a buyer elsewhere in the Union's
     * community number. Anything else — a Hungarian company with only its
     * community number, a non-EU national number — goes in neither field
     * rather than in the wrong one.
     *
     * @param  'tax_number'|'eu_vat'  $field
     */
    private function buyerTaxNumber(string $customerId, string $field): ?string
    {
        $identity = $this->customers->billingTaxIdentity($customerId);

        if ($identity === null || trim($identity->value) === '') {
            return null;
        }

        $hungarian = strtoupper($identity->country) === 'HU';

        return match (true) {
            $field === 'tax_number' && $identity->kind === 'tax_number' && $hungarian => $identity->value,
            $field === 'eu_vat' && $identity->kind === 'eu_vat' && ! $hungarian => $identity->value,
            default => null,
        };
    }

    /**
     * The rate, in the provider's own word for it.
     *
     * From the DETERMINATION, never from the amounts. Dividing the tax by the
     * net would be arithmetic standing in for a decision, and it has no
     * answer at all where the rate is zero: a reverse-charge supply and a
     * genuinely zero-rated one are both "0" by division and are different
     * statements on paper.
     *
     * And the words for the not-taxed-here cases come from CONFIGURATION, not
     * from a map written here. They are tax rules, an accountant owns them,
     * and the first version of this method had me choosing provider codes I
     * had no way to verify — see the table in `config/ventpay.php` and
     * HUMAN-QUEUE #3.
     */
    private function rateFor(string $billingDocumentId): string
    {
        $determination = $this->determination($billingDocumentId);

        if ($determination->treatment === TaxTreatment::ManualReview) {
            // A determination that says "I could not decide, a person must
            // look" — and nothing stopped a document being issued on it. The
            // rate would have come out "0" from the default branch below,
            // which is a POSITIVE claim to the tax authority: supplied here,
            // taxed at nothing. False data on a numbered document, undoable
            // only by a storno. The second reviewer found there was no guard
            // anywhere in Billing or Invoicing.
            throw RequestNotBuildable::because(sprintf(
                'The tax treatment of billing document %s is still awaiting human review; '
                .'no fiscal document may state a rate it does not have.',
                $billingDocumentId,
            ));
        }

        $configured = Config::get('ventpay.invoicing.szamlazz.vat_codes.'.$determination->treatment->value);

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        if ($determination->rateBps % 100 !== 0) {
            // `intdiv` truncated silently: Ireland's 13.5% is 1350 basis
            // points and came out as "13", on a document whose VAT amount is
            // 13.5% — and since the provider calculates nothing, it would
            // print both and contradict itself to a tax authority. A rate
            // that cannot be stated as whole percent needs the provider's own
            // word for it, which is a configuration entry nobody has written.
            throw RequestNotBuildable::because(sprintf(
                'Billing document %s is taxed at %s per cent, which this adapter cannot state: '
                .'the provider takes a whole-percent code, and a fractional rate needs its own entry.',
                $billingDocumentId,
                number_format($determination->rateBps / 100, 2),
            ));
        }

        return (string) intdiv($determination->rateBps, 100);
    }

    /**
     * The legal basis a zero-rated document has to quote.
     *
     * From configuration, and never from `TaxTreatment::reference()`, which
     * returns an internal English label — "domestic vat", "reverse charge".
     * That label was being printed on the invoice: on every Hungarian
     * document, in English, where Áfa tv. 169. § n) wants the words "fordított
     * adózás". A developer's word on a document a customer reads and the
     * authority is told about.
     */
    private function taxNote(string $billingDocumentId): ?string
    {
        $treatment = $this->determination($billingDocumentId)->treatment;
        $note = Config::get('ventpay.invoicing.szamlazz.vat_notes.'.$treatment->value);

        return is_string($note) && trim($note) !== '' ? $note : null;
    }

    /**
     * Whether the document carries no Hungarian VAT.
     *
     * A domestic supply does; everything else — reverse charge, OSS, outside
     * the scope — does not, and the provider has an element saying so whose
     * effect is that the document is not filed with the Hungarian authority.
     */
    private function outsideHungarianVat(string $billingDocumentId): bool
    {
        return $this->determination($billingDocumentId)->treatment !== TaxTreatment::Domestic;
    }

    private function determination(string $billingDocumentId): RecordedDetermination
    {
        $determination = $this->determinations->forDocument($billingDocumentId);

        if ($determination === null) {
            throw RequestNotBuildable::because(sprintf(
                'Billing document %s has no recorded tax determination, so there is no rate to state.',
                $billingDocumentId,
            ));
        }

        return $determination;
    }

    /**
     * When the document says payment is due.
     *
     * Configuration, because nothing here knows: collection is automatic and
     * no billing document carries a payment term. Zero days means "on the
     * day of supply", which is truthful for a card charge — and whether that
     * is what a Hungarian invoice should print is an accountant's call, named
     * in HUMAN-QUEUE #3 alongside the schema itself.
     */
    /**
     * The day of supply, from the ONE function the tax decision also reads
     * (`SupplyDate`): the last day of the period served, in the tenant's
     * calendar. It used to be the period end's UTC date, while the rate was
     * asked for a different day — across a rate change the invoice stated a
     * rate that was not in force on the date it printed (PR #63).
     */
    private function supplyDate(DocumentRef $document): string
    {
        if ($document->raisedAt === null) {
            throw RequestNotBuildable::because("Billing document {$document->id} does not say when it was raised.");
        }

        return SupplyDate::of($document->periodEnd, $this->tenantRecords->timezone(), $document->raisedAt);
    }

    private function dueDate(string $fulfilmentDate): string
    {
        $days = (int) Config::get('ventpay.invoicing.szamlazz.payment_terms_days', 0);

        return Carbon::parse($fulfilmentDate)->addDays(max($days, 0))->toDateString();
    }

    /**
     * What ventPay itself asked for (HUMAN-QUEUE #62 (c)) — the source of
     * truth a reconciliation compares the invoicer's own account against.
     *
     * Gated on `state = 'pending'`: it runs BEFORE the claim, while the
     * document may be under a first attempt or a retry alike, and the values
     * recomputed from a frozen billing document or a frozen credit note are
     * the same every time — so writing them again costs nothing and heals a
     * row whose earlier attempt failed before reaching this point. The gate
     * itself is a second line behind the schema's own one: the database
     * trigger refuses a DIFFERENT figure once one exists, but a row that has
     * already moved to `issued`/`failed`/`abandoned` between the build and
     * this write is not this attempt's to touch at all — the state check
     * turns that race into a silent no-op instead of a query that reaches the
     * trigger only to be refused.
     */
    private function recordExpectedAmounts(string $id, FiscalAmounts $amounts, ?FiscalExchangeRate $exchangeRate): void
    {
        $this->documents()->where('id', $id)->where('state', 'pending')->update([
            'expected_net_minor' => $amounts->net->amountMinor,
            'expected_vat_minor' => $amounts->vat->amountMinor,
            'expected_gross_minor' => $amounts->gross->amountMinor,
            'amount_currency' => $amounts->gross->currency->code,
            ...($exchangeRate === null ? [] : ['fx_rate_id' => $exchangeRate->rateId]),
            'updated_at' => Date::now(),
        ]);
    }

    private function recordIssued(string $id, int $attempt, string $digest, FiscalDocumentResult $result, IssueInvoiceRequest|CorrectionRequest|StornoRequest $request, string $issuerName): void
    {
        $now = Date::now();

        $this->database->connection()->transaction(function () use ($id, $attempt, $digest, $result, $now, $request, $issuerName): void {
            $recorded = $this->documents()
                ->where('id', $id)
                // Still the row we claimed. If something else issued this
                // document while we were at the provider, then two real
                // numbers exist for one supply — and overwriting the first
                // with the second would hide exactly the fact somebody has to
                // act on. The attempt row above keeps the second number.
                ->where('state', 'pending')
                ->update([
                    'state' => 'issued',
                    'external_id' => $result->externalId,
                    'number' => $result->number,
                    'nav_status' => $result->navStatus,
                    // Carried through rather than assumed. A row that says issued
                    // without saying whose issuance it was is a row the next
                    // reader takes for a real invoice.
                    'is_fiscal' => $result->isFiscal,
                    'issued_at' => $now,
                    // Snapshot for the public document page (M7.7): what the
                    // invoice said when it went out, not today's config.
                    'issuer_name' => $issuerName,
                    'due_on' => $request instanceof IssueInvoiceRequest ? $request->dueDate : null,
                    'attempts' => $attempt,
                    'last_error_code' => null,
                    // What the invoicer says it printed, when it said anything
                    // at all (HUMAN-QUEUE #62 (c)). Null on every driver that
                    // reports nothing — the null driver is not a real
                    // invoicer, and a query-back this adapter could not read a
                    // total off — and null is read downstream as "nothing
                    // reported to compare", never as a mismatch.
                    'reported_net_minor' => $result->reportedNet?->amountMinor,
                    'reported_gross_minor' => $result->reportedGross?->amountMinor,
                    // A total the answer carried but this adapter could not
                    // read — a different fact from both figures above being
                    // null, and the health check alarms on it precisely
                    // because "we cannot say" is not "nothing to compare".
                    'reported_unreadable' => $result->reportedUnreadable,
                    'updated_at' => $now,
                ]);

            if ($recorded === 0) {
                $this->recordOrphanedNumber($id, $attempt, $digest, $result);

                return;
            }

            $this->recordAttempt($id, $attempt, $digest, 'issued', null, null);

            $this->audit->record(
                action: 'fiscal_document.issued',
                resourceType: 'fiscal_document',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'number' => $result->number,
                    'nav_status' => $result->navStatus,
                    'attempts' => $attempt,
                ],
            );

            $this->publishIssued($id, $result, $now);
        });
    }

    /**
     * `invoice.issued` for the consumer apps (owner decision 2026-10-12,
     * HUMAN-QUEUE #120): the fiscal document exists, under this number. In the
     * same transaction as the `issued` state, so it is published exactly once
     * — the `pending → issued` update above is what a repeated attempt cannot
     * do twice. `is_fiscal` says whether a tax authority will ever see it (the
     * Null invoicer's NULL-INV- labels never are).
     */
    private function publishIssued(string $id, FiscalDocumentResult $result, Carbon $issuedAt): void
    {
        $row = $this->documents()->where('id', $id)->first(['billing_document_id', 'expected_gross_minor', 'amount_currency']);

        if ($row === null) {
            return;
        }

        $document = $this->documentsRead->find((string) $row->billing_document_id);

        $this->outbox->record(new OutboxEvent('invoice.issued', [
            'fiscal_document_id' => $id,
            'billing_document_id' => $document->id,
            'customer_id' => $document->customerId,
            'kind' => $result->kind->value,
            'number' => $result->number,
            'is_fiscal' => $result->isFiscal,
            'total_minor' => $row->expected_gross_minor === null ? $document->total->amountMinor : (int) $row->expected_gross_minor,
            'currency' => $row->amount_currency ?? $document->total->currency->code,
            'issued_at' => $issuedAt->toIso8601ZuluString(),
            'customer_ref' => $this->customers->externalRefOf($document->customerId),
        ]));
    }

    /**
     * Fetching the PDF and putting it away (specifikáció 13.4).
     *
     * Nothing here may fail the issuance. The number exists at the provider
     * and is reported to the tax authority; a document that fell back to
     * `pending` because a download timed out would be asked for again, and the
     * idempotency key is what stops that becoming a second invoice — not
     * something to lean on when the answer is simply "the file can wait".
     *
     * So a failure leaves `pdf_reference` null and says so. The next call
     * picks it up, and until then the row itself shows which documents are
     * issued without a file.
     */
    private function archivePdf(string $id, string $externalId): void
    {
        try {
            $reference = $this->archive->store($id, $this->invoicer->fetchPdf($externalId));
        } catch (InvoicerUnavailable|InvoicerRejected|InvalidArgumentException $e) {
            // The provider could not give us the file, or gave us something
            // that is not one. Both are ordinary, and both are recoverable.
            Log::warning('The invoice PDF could not be archived; the document is issued regardless.', [
                'fiscal_document_id' => $id,
                'reason' => SafeReason::of($e),
            ]);

            $this->recordArchiveFailure($id, $e);

            return;
        } catch (Throwable $e) {
            // Neither the provider nor the content: a misconfiguration, most
            // likely VENTVAULT_ENABLED with no vault behind it. Louder,
            // because nobody's next retry fixes it.
            Log::error('The invoice PDF could not be archived for a reason that is not the provider.', [
                'fiscal_document_id' => $id,
                'reason' => SafeReason::of($e),
            ]);

            $this->recordArchiveFailure($id, $e);

            return;
        }

        $this->documents()->where('id', $id)->update([
            'pdf_reference' => $reference,
            // Cleared: the file is here now, and a solved failure left on the
            // row is a permanent alarm for something that is over.
            'last_archive_error' => null,
            'updated_at' => Date::now(),
        ]);
    }

    private function recordArchiveFailure(string $id, Throwable $e): void
    {
        $this->documents()->where('id', $id)->update([
            // The class and a short reason. Not the provider's body and not
            // the buyer's name: this column outlives the log.
            'last_archive_error' => Str::limit($e::class.': '.SafeReason::of($e), 190, ''),
            'updated_at' => Date::now(),
        ]);
    }

    /**
     * A real number came back for a row that had already moved on.
     *
     * Two shapes, and they are different accidents rather than one:
     *
     * The row is `issued` — two real numbers exist for one supply, and the
     * second one has to be stornoed by a person. Overwriting the first with it
     * would hide the very fact somebody must act on.
     *
     * The row is `failed` or `abandoned` — worse, and quieter. Our own request
     * succeeded: an invoice exists at the provider, numbered and reported,
     * while the row says there is none. Nobody will ever storno it or send it
     * to the customer, because nothing in the system knows it exists. That is
     * the sixth prohibition inverted — not a number we invented, a real one we
     * lost.
     *
     * Either way the number goes into the attempts table and not only into a
     * log. The migration says that table is what a tax dispute is answered
     * with; a log line is gone in ninety days.
     */
    private function recordOrphanedNumber(string $id, int $attempt, string $digest, FiscalDocumentResult $result): void
    {
        $state = (string) $this->documents()->where('id', $id)->value('state');

        $this->recordAttempt(
            $id,
            $attempt,
            $digest,
            'issued',
            'duplicate_number',
            "number={$result->number} external_id={$result->externalId} row_state={$state}",
        );

        if ($state === 'issued') {
            Log::error(
                'A second fiscal number came back for an already-issued document; two numbers exist for one supply.',
                [
                    'fiscal_document_id' => $id,
                    'number_received' => $result->number,
                    'attempt' => $attempt,
                ]
            );

            return;
        }

        Log::error(
            'A real fiscal number came back for a closed document; an invoice exists that this system does not know.',
            [
                'fiscal_document_id' => $id,
                'number_received' => $result->number,
                'row_state' => $state,
                'attempt' => $attempt,
            ]
        );
    }

    private function recordAttempt(
        string $id,
        int $attempt,
        string $digest,
        string $outcome,
        ?string $errorCode,
        ?string $message,
    ): void {
        $now = Date::now();

        $this->database->connection()->table('fiscal_document_attempts')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'fiscal_document_id' => $id,
            'attempt' => $attempt,
            'payload_digest' => $digest,
            'outcome' => $outcome,
            'error_code' => $errorCode,
            // Truncated, and it is the adapter's already-redacted message —
            // never the provider's response body, which quotes the invoice back.
            'error_message' => $message === null ? null : Str::limit($message, 190, ''),
            'attempted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * What was sent, as a hash.
     *
     * The dispute question is whether the same thing was asked again, which a
     * digest answers — and it does not keep a buyer's name and address for the
     * eight years the document is kept.
     */
    private function digest(IssueInvoiceRequest|CorrectionRequest|StornoRequest $request): string
    {
        // The two shapes, each hashed over its OWN fields rather than a
        // lowest common denominator. A digest that skipped what makes a
        // correction a correction — the number it corrects, the amount coming
        // off — would answer "the same thing was asked again" about two
        // different documents.
        if ($request instanceof StornoRequest) {
            // A storno makes no claim about amounts — it says the supply did
            // not happen — so its identity is the number it cancels and the
            // operation that asked for it.
            return hash('sha256', implode('|', ['storno', $request->number, $request->idempotencyKey]));
        }

        // Everything that makes the document what it is — the buyer, the
        // three amounts, the rate, the dates — so "the same thing was asked
        // again" is answered about the whole request and not a summary of it.
        $parts = [
            $request instanceof CorrectionRequest ? 'correction' : 'invoice',
            $request->documentReference,
            $request instanceof CorrectionRequest ? $request->number : '',
            $request->buyer->name,
            $request->buyer->postalCode,
            $request->buyer->city,
            $request->buyer->street,
            (string) $request->amounts->net->amountMinor,
            (string) $request->amounts->vat->amountMinor,
            (string) $request->amounts->gross->amountMinor,
            $request->amounts->gross->currency->code,
            $request->amounts->rate,
            $request->buyer->country,
            (string) $request->buyer->taxNumber,
            $request->fulfilmentDate,
            $request->dueDate,
            // The three that come from CONFIGURATION, and therefore the three
            // that can change between an attempt and its retry without
            // anything in the document moving. Left out, a deployment that
            // switched the language would let a retry send a materially
            // different document under the same idempotency key while the
            // reissue guard said "the same thing was asked again".
            $request->paymentMethod,
            $request->language,
            (string) $request->taxReference,
            $request->outsideHungarianVat ? 'no-hu-vat' : 'hu-vat',
            $request->idempotencyKey,
        ];

        // The rate (M6.16), only when there is one — see below.
        if ($request->exchangeRate !== null) {
            $parts[] = 'fx:'.$request->exchangeRate->perUnit;
        }

        // The community number (#119) only when there is one: appended
        // unconditionally it would change the digest of every document issued
        // before the field existed. A pending EU-buyer document retried after
        // this change DOES read as a different request — its number moved
        // from `adoszam` to `adoszamEU`, which is the fix, and the attempt
        // history says so.
        if ($request->buyer->euVatNumber !== null && $request->buyer->euVatNumber !== '') {
            $parts[] = 'eu:'.$request->buyer->euVatNumber;
        }

        // A token package's line name and voucher note (#84), the same way:
        // only when present, so no earlier digest moves. The note comes from
        // configuration, and a token invoice first attempted before this
        // release and retried after it does send a different document — the
        // history has to say so, not "the same thing was asked again".
        if ($request instanceof IssueInvoiceRequest && $request->lineDescription !== null) {
            $parts[] = 'desc:'.$request->lineDescription;
        }

        if ($request instanceof IssueInvoiceRequest && $request->remark !== null) {
            $parts[] = 'remark:'.$request->remark;
        }

        return hash('sha256', implode('|', $parts));
    }

    private function documents(): Builder
    {
        return $this->database->connection()->table('fiscal_documents');
    }

    /**
     * The active account must be the provider this world issues through (A3
     * review): a document issued on the Számlázz.hu test account and recorded
     * against a NULL account is misattributed — the thing the account switch
     * forbids. Checked before anything is written; a missing account is the
     * caller's own error, raised just below.
     */
    private function assertIssuesThrough(?object $account): void
    {
        if ($account === null) {
            return;
        }

        $driver = InvoicerFactory::driverFor($this->tenants->mode());

        if ((string) $account->provider !== $driver) {
            throw new RuntimeException(sprintf(
                'The active invoicer account is a %s account and this world issues through %s; register the right one (ventpay:register-invoicer-account).',
                (string) $account->provider,
                $driver,
            ));
        }
    }
}
