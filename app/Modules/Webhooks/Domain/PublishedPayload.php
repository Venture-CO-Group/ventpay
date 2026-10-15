<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

use Illuminate\Support\Facades\Config;

/**
 * What of an event's payload may be published (HUMAN-QUEUE #64).
 *
 * AN ALLOW-LIST: only the fields the event's recorded list names
 * (`ventpay.webhooks.published_fields`) leave. The outbox payload is written
 * for our own listeners — the ledger mapper, the entitlement cache, dunning —
 * and a field nobody decided to publish is not published. The deny-list this
 * replaced let one through twice (a credit note's counter-account amounts, a
 * provider's charge reference) before anybody named them.
 *
 * Two lists stay beside it, as defence rather than as the rule:
 *
 * - PROSE — fields a person types — go out as `[not published]` even when
 *   listed, so a consumer knows one existed without reading it;
 * - INTERNAL — bookkeeping fields — never leave even if a list named them by
 *   mistake; a contract test refuses any list that does.
 *
 * A listed field whose value is an array is dropped: the lists record flat
 * fields, and nothing nested has been decided on.
 *
 * NO `display` FIELD, EVER (HUMAN-QUEUE #98, owner decision 2026-10-01). The
 * `/v1` `display` field (a localized, human-readable form of a `Money`) is
 * additive on request/response pairs, where a language was negotiated for
 * THIS caller's THIS request. A webhook has neither: it is recorded once and
 * may be delivered, retried or re-read long after, by a worker that never
 * had a request to negotiate a language on. Every money field reaching this
 * allow-list is a flat `amount_minor`/`currency` pair for that reason — never
 * a `Money::toArrayLocalized()` — and `display` names no event's field list,
 * so even a future payload that carried one would be dropped the same way
 * any other un-allowlisted field is (`tests/Contract/PublishedWebhookPayloadsTest.php`).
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
        'ledger_billing_document_id',
        'ledger_recovered_net_minor',
        'ledger_restored_tax_minor',
        'ledger_receivable_tax_minor',
        'ledger_excess_minor',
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
    public function of(string $eventName, array $payload): array
    {
        $allowed = self::fieldsFor($eventName);
        $published = [];

        foreach ($allowed as $field) {
            if (! array_key_exists($field, $payload) || self::isInternal($field)) {
                // Absent stays absent: a listed field an event does not carry
                // is not invented as null.
                continue;
            }

            $value = $this->scrub($field, $payload[$field]);

            if ($value !== null || $payload[$field] === null) {
                $published[$field] = $value;
            }
        }

        return $published;
    }

    /**
     * The recorded fields of a publishable event; none for any other.
     *
     * @return list<string>
     */
    public static function fieldsFor(string $eventName): array
    {
        /** @var array<string, list<string>> $fields */
        $fields = Config::get('ventpay.webhooks.published_fields', []);

        return $fields[$eventName] ?? [];
    }

    public static function isInternal(string $field): bool
    {
        return in_array(strtolower($field), self::INTERNAL, true);
    }

    private function scrub(string $field, mixed $value): mixed
    {
        if (in_array(strtolower($field), self::PROSE, true)) {
            // Present, and marked. Dropping the key entirely would make a
            // consumer think the event never had one.
            return self::REDACTED;
        }

        if (is_array($value)) {
            // A recorded field is a scalar. Everything inside an array would
            // be judged by the deny-list alone — the rule this class stopped
            // trusting — so a nested value is not published until somebody
            // records what of it may be.
            return null;
        }

        return $value;
    }
}
