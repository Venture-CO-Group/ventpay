<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use DateTimeImmutable;
use Exception;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

/**
 * Domain event to journal entry, in one place (specifikáció 14.3).
 *
 * One place because the alternative is a mapping per module, and then the
 * question "why is revenue this number" has as many answers as there are
 * modules. Here it has one, and it is reviewable in a single file.
 *
 * The table is CONFIGURATION rather than code, for the same reason the tax
 * decision tree is: the chart of accounts is waiting for an accountant
 * (HUMAN-QUEUE #1), and when their answer arrives it should be a deployment,
 * not a release. What stays in code is the part an accountant does not decide:
 * how an amount is derived from an event, that an entry must balance, and that
 * nothing may be guessed.
 *
 * The mapper is deliberately pure — event in, draft out, no reads. That is
 * what makes the golden fixtures meaningful: a scenario is a list of events
 * and a list of expected lines, with nothing else in between to explain a
 * difference.
 */
final class LedgerMapper
{
    /**
     * @return JournalEntryDraft|null null when the event is not a ledger event,
     *                                which most domain events are not
     */
    public function map(OutboxEvent $event): ?JournalEntryDraft
    {
        // Loosely typed on purpose: what comes back is whatever the
        // configuration holds at that dot path, and the point of the check
        // below is that it may not be a mapping at all.
        /** @var mixed $mapping */
        $mapping = Config::get('ventpay.ledger.mappings.'.$event->name);

        if ($mapping === null) {
            return null;
        }

        if (! is_array($mapping)
            || ! isset($mapping['description'], $mapping['lines'])
            || ! is_array($mapping['lines'])
            || ! is_string($mapping['description'])) {
            // The event name travels down the configuration's dot path, so an
            // event called `tokens` would come back as the branch holding
            // `consumed` and `expired` — a shape that is not a mapping. Named
            // here rather than left to become a TypeError three lines down.
            throw UnmappedLedgerEvent::malformedMapping($event->name);
        }

        if ($this->isBookedElsewhere($event, $mapping)) {
            return null;
        }

        $currency = $this->currency($event);
        $roles = $this->roles($event, $currency);

        if ($this->isEntirelyZero($roles, $mapping['lines'])) {
            // Nothing to book. A hundred per cent coupon leaves a real
            // document with no amounts, and every line would be dropped as
            // zero — which arrives at the entry as "needs at least two lines",
            // a message about the wrong thing, six retries later, in a dead
            // letter.
            return null;
        }

        $lines = [];

        foreach ($mapping['lines'] as $line) {
            $amount = $roles[$line['amount']]
                ?? throw UnmappedLedgerEvent::unknownRole($event->name, $line['amount']);

            if ($amount->isZero()) {
                // Dropped, not written as zero. A zero VAT line asserts that
                // there was VAT and it happened to be none; under reverse
                // charge there was none to have. The distinction is the whole
                // of what a reverse-charge invoice claims.
                continue;
            }

            $lines[] = $line['side'] === 'debit'
                ? JournalLineDraft::debit($line['account'], $amount, $this->placeholderHuf($amount))
                : JournalLineDraft::credit($line['account'], $amount, $this->placeholderHuf($amount));
        }

        $draft = new JournalEntryDraft(
            description: $mapping['description'],
            currency: $currency,
            lines: $lines,
            occurredAt: $this->occurredAt($event),
        );

        if (! $draft->isBalanced()) {
            // Caught here rather than at the database. The constraint would
            // refuse it too, and say so with the name of a check — this says
            // which mapping is wrong.
            throw UnmappedLedgerEvent::unbalanced(
                $event->name,
                (string) $draft->debitTotal()->amountMinor,
                (string) $draft->creditTotal()->amountMinor,
            );
        }

        return $draft;
    }

    /**
     * Whether another event books this one's document (M6.4b).
     *
     * A token-package document is finalised like any other — the invoicer and
     * the payment run on `billing_document.finalized` — but it is booked by
     * `token_package.purchased`: the gross is a liability and not revenue. Both
     * booking would put the claim on the books twice. So the document's events
     * carry `ledger_scope`, and a mapping names the scopes it steps aside for.
     *
     * A scope the mapping does NOT name stops loudly. A write-off on a token
     * document would book the net to 5300 and leave the 2300 liability
     * standing — balanced, and wrong — so the absence of a rule is a refusal,
     * not a licence to book as usual.
     *
     * @param  array<mixed>  $mapping
     */
    private function isBookedElsewhere(OutboxEvent $event, array $mapping): bool
    {
        if (! array_key_exists('ledger_scope', $event->payload)) {
            return false;
        }

        $scope = $event->payload['ledger_scope'];

        if (! is_string($scope)) {
            throw UnmappedLedgerEvent::malformedScope($event->name, get_debug_type($scope));
        }

        $steps = $mapping['skip_scopes'] ?? [];

        if (is_array($steps) && in_array($scope, $steps, true)) {
            return true;
        }

        throw UnmappedLedgerEvent::unhandledScope($event->name, $scope);
    }

    /**
     * When the thing happened, which is not when it is booked.
     *
     * The relay can be minutes behind or, after an outage, days. Today's date
     * would then pick today's quotation for a conversion that belongs to
     * Friday — a forint figure nobody published for that supply. So an event
     * that knows its own moment says so, and this uses it.
     */
    private function occurredAt(OutboxEvent $event): DateTimeImmutable
    {
        // The producer's own statement first, then the moment the relay
        // recorded. Only when neither exists is "now" the honest answer, and
        // that is a directly-constructed event rather than a published one.
        $stated = $event->payload['occurred_at'] ?? $event->occurredAt;

        if ($stated !== null && ! is_string($stated)) {
            // Present and unusable. Falling through to "now" here would throw
            // away the relay's own timestamp as well, and date the conversion
            // to the day of delivery — silently, which is the shape of mistake
            // the amount checks above exist to stop.
            throw UnmappedLedgerEvent::notAnAmount($event->name, 'occurred_at', get_debug_type($stated));
        }

        if (is_string($stated)) {
            try {
                return new DateTimeImmutable($stated);
            } catch (Exception) {
                throw UnmappedLedgerEvent::missingField($event->name, 'occurred_at');
            }
        }

        return Date::now()->toDateTimeImmutable();
    }

    /**
     * The amounts an event offers, by the name a mapping can ask for.
     *
     * Named roles rather than expressions in the configuration: an accountant
     * reviewing the table should be reading account codes and sides, not
     * arithmetic — and a configuration file that evaluates expressions is a
     * configuration file that can be made to do anything.
     *
     * @return array<string, Money>
     */
    private function roles(OutboxEvent $event, Currency $currency): array
    {
        $roles = [];

        $fields = [
            'total' => 'total_minor',
            'amount' => 'amount_minor',
            'tax' => 'tax_minor',
            'fee' => 'fee_minor',
            // A credit note's two sides: what stops being owed to us, and what
            // starts being owed to them. Their sum is the total, and the
            // entry's balance check is what proves the producer got the split
            // right.
            'receivable_relief' => 'receivable_relief_minor',
            'refund_due' => 'refund_due_minor',
            // What is still standing on a document, and its tax — what a void
            // takes back. Separate from `total`/`tax` because a voided event
            // PUBLISHES `total_minor` as the document's total (the /v1 webhook
            // contract), while the ledger must reverse only what a credit note
            // has not already reversed through its own entry.
            //
            // `ledger_`-PREFIXED, and on the webhook blocklist: the published
            // payload is a deny-list, so an unprefixed internal field would go
            // out on /v1 — the first version of this did exactly that.
            'outstanding' => 'ledger_outstanding_minor',
            'outstanding_tax' => 'ledger_outstanding_tax_minor',
            // A written-off claim's recovery, split by its producer (#91):
            // other income, VAT restored, VAT still on the receivable, and what
            // goes beyond the claim. Internal, like the two above.
            'recovered_net' => 'ledger_recovered_net_minor',
            'restored_tax' => 'ledger_restored_tax_minor',
            'receivable_tax' => 'ledger_receivable_tax_minor',
            'excess' => 'ledger_excess_minor',
        ];

        foreach ($fields as $role => $field) {
            if (! array_key_exists($field, $event->payload)) {
                continue;
            }

            $value = $event->payload[$field];

            // An integer, and nothing that can be turned into one. `null`
            // casts to zero, and a zero line is dropped — so a missing tax
            // figure would produce a BALANCED entry claiming the supply was
            // reverse-charged, with the revenue overstated by the VAT and
            // nothing owed to the tax authority. A float casts by truncation,
            // which is the first prohibition arriving through a JSON payload,
            // and "12 700" casts to 12.
            if (! is_int($value)) {
                throw UnmappedLedgerEvent::notAnAmount($event->name, $field, get_debug_type($value));
            }

            $roles[$role] = Money::of($value, $currency);
        }

        // The net of an amount and its tax, which is the one derivation the
        // table needs and the one an event never carries: subtotal and total
        // can disagree by a discount, and the revenue line follows what was
        // actually invoiced.
        if (isset($roles['total'], $roles['tax'])) {
            $roles['net'] = $roles['total']->minus($roles['tax']);
        }

        if (isset($roles['outstanding'], $roles['outstanding_tax'])) {
            $roles['outstanding_net'] = $roles['outstanding']->minus($roles['outstanding_tax']);
        }

        return $roles;
    }

    /**
     * Whether every amount THE MAPPING USES is zero.
     *
     * Only the roles its lines name. The first version checked every amount
     * the event offered, and a voided event offers the document's published
     * `total_minor` beside the `outstanding_*` figures its mapping reads — so
     * a document credited in full and then voided, with nothing left to
     * reverse, fell through to "a journal entry needs at least two lines".
     *
     * A named role the event does not carry is NOT zero: it returns false,
     * and the line loop below throws `unknownRole` — loudly, rather than
     * treating a missing figure as nothing to book.
     *
     * @param  array<string, Money>  $roles
     * @param  array<mixed>  $lines
     */
    private function isEntirelyZero(array $roles, array $lines): bool
    {
        foreach ($lines as $line) {
            $role = is_array($line) && is_string($line['amount'] ?? null) ? $line['amount'] : null;

            if ($role === null || ! isset($roles[$role]) || ! $roles[$role]->isZero()) {
                return false;
            }
        }

        return $lines !== [];
    }

    private function currency(OutboxEvent $event): Currency
    {
        $code = $event->payload['currency'] ?? null;

        if (! is_string($code)) {
            throw UnmappedLedgerEvent::missingField($event->name, 'currency');
        }

        $exponent = Config::get('ventpay.money.exponents.'.$code);

        if (! is_int($exponent)) {
            throw UnmappedLedgerEvent::unknownCurrency($event->name, $code);
        }

        return new Currency($code, $exponent);
    }

    /**
     * The forint column, before normalisation.
     *
     * A line cannot be built without one, and the real figure is not a
     * per-line question: converting each line on its own and rounding each
     * one lets the forint debits and credits differ by a fillér while the
     * original currency balances exactly. The entry's total is converted once
     * and allocated across the lines — see HufNormalisation — so this is a
     * placeholder that the normaliser replaces, and it is the true value for
     * the case that needs no conversion.
     */
    private function placeholderHuf(Money $amount): Money
    {
        return $amount->currency->code === 'HUF'
            ? $amount
            : Money::zero(new Currency('HUF', 0));
    }
}
