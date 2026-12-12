<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Domain\ListKind;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionBrowse;
use Illuminate\Support\Carbon;

/**
 * What a list's side drawer shows for `?open=<id>` (UI v2 U5).
 *
 * READ THROUGH THE DOMAIN `Browse` CONTRACTS, inside the bound tenant and
 * world — so another tenant's id, the other world's id and a made-up one are
 * the same `null`, which the screen shows as "not found" and nobody can tell
 * apart.
 *
 * STRUCTURE, NOT SENTENCES. A field is a key, a value and the way to read the
 * value; a timeline event is a kind, a moment and its code. The words are the
 * screen's, in the viewer's language. Money arrives formatted.
 *
 * METADATA: NONE OF THESE RESOURCES HAS A METADATA COLUMN YET, so the map is
 * empty and `metadataEditable` is false — the drawer shows the editor
 * read-only, and the write path does not exist rather than being a switch
 * left off. The day a resource gains the storage, it flips here, together
 * with its audited, idempotent write.
 *
 * @phpstan-type Field array{key: string, value: string|int|bool|null, as: 'text'|'state'|'date'|'datetime'|'money'|'number'|'bool'|'interval', unit?: string}
 * @phpstan-type Event array{id: string, kind: string, at: string, state: string|null, code: string|null, amount: string|null}
 */
final readonly class ListDrawer
{
    private const TIMELINE_MAX = 30;

    public function __construct(
        private CustomerBrowse $customers,
        private SubscriptionBrowse $subscriptions,
        private PaymentBrowse $payments,
        private BillingDocumentBrowse $documents,
        private DunningBrowse $dunning,
        private TokenBrowse $tokens,
        private Merchants $merchants,
        private MerchantPayments $merchantPayments,
    ) {}

    /**
     * @return array{id: string, kind: string, fields: list<Field>, timeline: list<Event>, metadata: array<string, string>, metadataEditable: bool}|null
     */
    public function for(ListKind $kind, string $id, string $locale): ?array
    {
        $found = match ($kind) {
            ListKind::Customers => $this->customer($id),
            ListKind::Subscriptions => $this->subscription($id),
            ListKind::Payments => $this->payment($id, $locale),
            ListKind::Documents => $this->document($id, $locale),
            ListKind::Dunning => $this->dunningProcess($id),
            ListKind::Tokens => $this->wallet($id),
            ListKind::Merchants => $this->merchant($id),
            ListKind::MerchantPayments => $this->merchantPayment($id, $locale),
        };

        if ($found === null) {
            return null;
        }

        usort($found['timeline'], fn (array $a, array $b): int => strcmp($a['at'], $b['at']));

        return [
            'id' => $id,
            'kind' => $kind->value,
            'fields' => $found['fields'],
            'timeline' => array_slice($found['timeline'], -self::TIMELINE_MAX),
            'metadata' => [],
            'metadataEditable' => false,
        ];
    }

    /** @return array{fields: list<Field>, timeline: list<Event>}|null */
    private function customer(string $id): ?array
    {
        $c = $this->customers->profile($id);

        return $c === null ? null : [
            'fields' => [
                $this->f('name', $c->name),
                $this->f('email', $c->email),
                $this->f('currency', $c->currency),
                $this->f('createdAt', $c->createdAt->toDateString(), 'date'),
            ],
            // The only fact the customer contract keeps with a date is the
            // creation; documents and payments have their own drawers.
            'timeline' => [$this->e("{$id}:created", 'customer.created', $c->createdAt)],
        ];
    }

    /** @return array{fields: list<Field>, timeline: list<Event>}|null */
    private function subscription(string $id): ?array
    {
        $s = $this->subscriptions->detail($id);

        if ($s === null) {
            return null;
        }

        return [
            'fields' => [
                $this->f('state', $s->state->value, 'state'),
                $this->f('currency', $s->currency),
                // STRUCTURE, not "1 month": the count and the unit, and the
                // dictionary makes the words (plural rules included).
                $this->f('interval', $s->intervalCount, 'interval', $s->billingInterval),
                $this->f('periodStart', $s->currentPeriodStart->toDateString(), 'date'),
                $this->f('periodEnd', $s->currentPeriodEnd->toDateString(), 'date'),
                $this->f('cancelAtPeriodEnd', $s->cancelAtPeriodEnd, 'bool'),
                $this->f('endedAt', $s->endedAt?->toDateString(), 'date'),
            ],
            'timeline' => array_map(
                fn ($e): array => $this->e($e->id, 'subscription.state', $e->occurredAt, state: $e->to->value, code: $e->reason),
                $this->subscriptions->events($id),
            ),
        ];
    }

    /** @return array{fields: list<Field>, timeline: list<Event>}|null */
    private function payment(string $id, string $locale): ?array
    {
        $p = $this->payments->detail($id);

        if ($p === null) {
            return null;
        }

        $events = [];

        if ($p->createdAt !== null) {
            $events[] = $this->e("{$id}:created", 'payment.created', $p->createdAt, amount: $p->amount->displayIn($locale));
        }

        foreach ($this->payments->attempts($id) as $a) {
            $events[] = $this->e("{$id}:attempt:{$a->ordinal}", 'payment.attempt', $a->attemptedAt, state: $a->state->value, code: $a->failureCode);
        }

        if ($p->settledAt !== null) {
            $events[] = $this->e("{$id}:settled", 'payment.settled', $p->settledAt);
        }

        foreach ($this->payments->refunds($id) as $r) {
            $events[] = $this->e($r->id, 'payment.refund', $r->refundedAt ?? $p->createdAt ?? Carbon::now(), state: $r->state->value, code: $r->failureCode, amount: $r->amount->displayIn($locale));
        }

        foreach ($this->payments->disputes($id) as $d) {
            $events[] = $this->e($d->id, 'payment.dispute', $d->openedAt, state: $d->state->value, amount: $d->amount->displayIn($locale));
        }

        return [
            // NO PROVIDER REFERENCE, no method id: the seventh prohibition.
            'fields' => [
                $this->f('state', $p->state->value, 'state'),
                $this->f('amount', $p->amount->displayIn($locale), 'money'),
                $this->f('failureCode', $p->failureCode),
                $this->f('createdAt', $p->createdAt?->toDateString(), 'date'),
                $this->f('settledAt', $p->settledAt?->toDateString(), 'date'),
            ],
            'timeline' => $events,
        ];
    }

    /** @return array{fields: list<Field>, timeline: list<Event>}|null */
    private function document(string $id, string $locale): ?array
    {
        $d = $this->documents->detail($id);

        if ($d === null) {
            return null;
        }

        $balance = $this->documents->balances([$d])[$d->id] ?? null;
        $events = [];

        foreach ([
            'document.raised' => $d->raisedAt, 'document.finalized' => $d->finalizedAt,
            'document.written_off' => $d->writtenOffAt, 'document.voided' => $d->voidedAt,
        ] as $kind => $at) {
            if ($at !== null) {
                $events[] = $this->e("{$id}:{$kind}", $kind, $at);
            }
        }

        foreach ($this->payments->forDocument($id) as $p) {
            $events[] = $this->e($p->id, 'payment.attempt', $p->settledAt ?? $p->createdAt ?? Carbon::now(), state: $p->state->value, code: $p->failureCode, amount: $p->amount->displayIn($locale));
        }

        return [
            'fields' => [
                $this->f('status', $d->status->value, 'state'),
                $this->f('periodStart', $d->periodStart->toDateString(), 'date'),
                $this->f('periodEnd', $d->periodEnd->toDateString(), 'date'),
                $this->f('total', $d->total->displayIn($locale), 'money'),
                $this->f('owed', $balance?->owed instanceof Money ? $balance->owed->displayIn($locale) : null, 'money'),
                $this->f('finalizedAt', $d->finalizedAt?->toDateString(), 'date'),
            ],
            'timeline' => $events,
        ];
    }

    /** @return array{fields: list<Field>, timeline: list<Event>}|null */
    private function dunningProcess(string $id): ?array
    {
        $p = $this->dunning->detail($id);

        if ($p === null) {
            return null;
        }

        $events = [$this->e("{$id}:started", 'dunning.started', $p->startedAt)];

        foreach ($this->dunning->attempts($id) as $a) {
            $events[] = $this->e("{$id}:attempt:{$a->attempt}", 'dunning.attempt', $a->attemptedAt, state: $a->outcome->value, code: $a->failureCode);
        }

        if ($p->endedAt !== null) {
            $events[] = $this->e("{$id}:ended", 'dunning.ended', $p->endedAt, state: $p->state);
        }

        return [
            'fields' => [
                $this->f('state', $p->state, 'state'),
                $this->f('attempts', $p->attempts, 'number'),
                $this->f('plannedAttempts', $this->dunning->plannedAttempts($p), 'number'),
                $this->f('nextAttemptAt', $p->nextAttemptAt?->toIso8601String(), 'datetime'),
                $this->f('lastFailureCode', $p->lastFailureCode),
                $this->f('startedAt', $p->startedAt->toDateString(), 'date'),
            ],
            'timeline' => $events,
        ];
    }

    /** @return array{fields: list<Field>, timeline: list<Event>}|null */
    private function wallet(string $id): ?array
    {
        $w = $this->tokens->detail($id);

        if ($w === null) {
            return null;
        }

        $n = 0;

        return [
            'fields' => [
                $this->f('productKey', $w->productKey),
                $this->f('balance', $w->balance, 'number'),
                $this->f('overdraftLimit', $w->overdraftLimit, 'number'),
                $this->f('lowBalanceThreshold', $w->lowBalanceThreshold, 'number'),
                $this->f('lowBalance', $w->isLow(), 'bool'),
            ],
            'timeline' => array_map(
                // Units, signed, as the wallet keeps them — no money here.
                fn ($t): array => $this->e("{$id}:tx:".$n++, 'token.'.$t->kind->value, $t->createdAt, amount: (string) $t->amount),
                // Newest first from the wallet; the timeline reads oldest first.
                array_reverse($this->tokens->transactions($id, null, 25)->transactions),
            ),
        ];
    }

    /**
     * Connect V6a: a merchant — its state and what it still owes the
     * provider, as ventPay's codes; never the provider's name or account.
     *
     * @return array{fields: list<Field>, timeline: list<Event>}|null
     */
    private function merchant(string $id): ?array
    {
        $m = $this->merchants->find($id);

        if ($m === null) {
            return null;
        }

        return [
            'fields' => [
                $this->f('name', $m->displayName),
                $this->f('status', $m->status->value, 'state'),
                $this->f('chargesEnabled', $m->chargesEnabled, 'bool'),
                $this->f('payoutsEnabled', $m->payoutsEnabled, 'bool'),
                $this->f('currentlyDue', count($m->currentlyDue), 'number'),
                $this->f('pastDue', count($m->pastDue), 'number'),
                $this->f('disabledReason', $m->disabledReason?->value),
                $this->f('currency', $m->currency),
                $this->f('createdAt', $m->createdAt->toDateString(), 'date'),
            ],
            'timeline' => [$this->e("{$id}:created", 'merchant.created', $m->createdAt)],
        ];
    }

    /**
     * Connect V6a: a guest's payment to a merchant, with its refunds.
     *
     * @return array{fields: list<Field>, timeline: list<Event>}|null
     */
    private function merchantPayment(string $id, string $locale): ?array
    {
        $p = $this->merchantPayments->find($id);

        if ($p === null) {
            return null;
        }

        $events = [$this->e("{$id}:created", 'merchant_payment.created', Carbon::instance($p->createdAt), amount: $p->amount->displayIn($locale))];

        if ($p->succeededAt !== null) {
            $events[] = $this->e("{$id}:succeeded", 'merchant_payment.succeeded', Carbon::instance($p->succeededAt));
        }

        foreach ($this->merchantPayments->refundsOf($id) as $r) {
            $events[] = $this->e($r->id, 'merchant_payment.refund', Carbon::instance($r->createdAt), state: $r->status->value, amount: $r->amount->displayIn($locale));
        }

        return [
            'fields' => [
                $this->f('status', $p->status->value, 'state'),
                $this->f('amount', $p->amount->displayIn($locale), 'money'),
                $this->f('refunded', $p->amountRefunded->displayIn($locale), 'money'),
                $this->f('purpose', $p->purpose->value),
                $this->f('offSession', $p->offSession, 'bool'),
                $this->f('disputed', $p->disputed, 'bool'),
                $this->f('failureCode', $p->failureCode?->value),
                $this->f('createdAt', $p->createdAt->format('Y-m-d'), 'date'),
            ],
            'timeline' => $events,
        ];
    }

    /**
     * @param  'text'|'state'|'date'|'datetime'|'money'|'number'|'bool'|'interval'  $as
     * @return Field
     */
    private function f(string $key, string|int|bool|null $value, string $as = 'text', ?string $unit = null): array
    {
        return $unit === null
            ? ['key' => $key, 'value' => $value, 'as' => $as]
            : ['key' => $key, 'value' => $value, 'as' => $as, 'unit' => $unit];
    }

    /** @return Event */
    private function e(string $id, string $kind, Carbon $at, ?string $state = null, ?string $code = null, ?string $amount = null): array
    {
        return ['id' => $id, 'kind' => $kind, 'at' => $at->copy()->utc()->format('Y-m-d\\TH:i:s\\Z'), 'state' => $state, 'code' => $code, 'amount' => $amount];
    }
}
