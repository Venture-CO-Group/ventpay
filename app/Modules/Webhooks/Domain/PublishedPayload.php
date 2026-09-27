<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

/**
 * What of an event's payload may be published.
 *
 * The outbox payload is written for US — the ledger mapper, the entitlement
 * cache, the dunning listener — and some of it is prose a person typed:
 * `billing_document.voided` carries the operator's own words for why. Inside
 * the building that is useful. Published, it is somebody's free text crossing
 * a trust boundary into a consumer's logs, screenshots and support tickets,
 * with no retention rule on the other side and no way to take it back.
 *
 * The repository already refuses free text in durable places elsewhere — a
 * subscription event stores the CODE and not the note. This applies the same
 * rule at the edge.
 *
 * A deny-list, and the weakness is stated rather than hidden: a field nobody
 * listed goes out. It fails toward publishing, which is why a new event on the
 * deliverable list is a decision somebody makes on purpose, and why the names
 * below are the ones a person can type into.
 *
 * THAT WEAKNESS HAS NOW COST SOMETHING ONCE. A credit note's two
 * counter-account amounts went out because nobody had named them, and the
 * contract test beside this class did not catch it — it only checked that
 * every deliverable event HAD a recorded field list, never that the list
 * matched a real payload. An allow-list driven by those lists is the right
 * shape, and it is a `/v1` decision rather than a refactor, because it would
 * stop fields that go out today. HUMAN-QUEUE #64 carries it.
 */
final readonly class PublishedPayload
{
    /**
     * Fields a human writes, which therefore do not leave.
     *
     * @var list<string>
     */
    private const PROSE = ['reason', 'note', 'notes', 'explanation', 'comment', 'description', 'detail'];

    /**
     * Bookkeeping internals, which therefore do not leave either.
     *
     * A credit note's payload carries the split between the two
     * counter-accounts — how much of it releases a claim and how much becomes
     * money to give back. The ledger needs both; a consumer app needs neither,
     * and publishing them puts our chart of accounts on the other side of a
     * trust boundary as a `/v1` addition nobody decided on.
     *
     * DROPPED, not marked. `[not published]` is right for prose, where a
     * consumer should know a note existed and that we are not sending it.
     * Here there is nothing for them to know: the fields are an artefact of
     * how we book it.
     *
     * @var list<string>
     */
    private const INTERNAL = [
        'receivable_relief_minor',
        'refund_due_minor',
        // The PROVIDER'S own name for a charge. The seventh prohibition is
        // explicit that a PSP-specific field has no place in the public API or
        // in a consumer app, and `pi_3Oq1aB…` is as PSP-specific as a value
        // gets: it names Stripe, and a consumer built on it breaks the day a
        // tenant moves to another provider.
        //
        // It was going out — the deny-list let it — while the recorded field
        // list for `billing_document.paid` never mentioned it. Dropping it
        // therefore aligns what leaves with what was ever promised; it does
        // not take away a documented `/v1` field. Reconciliation against the
        // provider is ours to do, and `ventpay:reconcile` is where it happens.
        'payment_reference',
        // What a void leaves for the ledger to reverse, and the quotation
        // date to convert it at. The ledger's business; the first version
        // named them without the prefix, and this deny-list let them out.
        'ledger_outstanding_minor',
        'ledger_outstanding_tax_minor',
        'ledger_fx_as_of',
        // Which event books a document (M6.4b): a token-package document's
        // `billing_document.*` events step aside for `token_package.*`. How
        // we book it, not what happened.
        'ledger_scope',
    ];

    public const REDACTED = '[not published]';

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function of(array $payload): array
    {
        $published = [];

        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), self::INTERNAL, true)) {
                continue;
            }

            if (in_array(strtolower((string) $key), self::PROSE, true)) {
                // Present, and marked. Dropping the key entirely would make a
                // consumer think the event never had one, and the next person
                // to read the contract would add it back.
                $published[$key] = self::REDACTED;

                continue;
            }

            $published[$key] = is_array($value) ? $this->of($value) : $value;
        }

        return $published;
    }
}
