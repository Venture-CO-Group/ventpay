<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

/**
 * Specifikáció 12.2, as a table.
 *
 * The diagram runs one way — a payment gathers what it needs, is confirmed,
 * may be challenged, processes, and ends. What the table adds is the part a
 * diagram cannot say: which ways back exist. A failed payment does not become
 * a pending one, and a settled one never moves at all, because money that has
 * arrived cannot be un-arrived by a state change — only by a refund, which is
 * its own record.
 */
final class PaymentStateMachine
{
    /**
     * @var array<string, list<PaymentState>>
     */
    private const ALLOWED = [
        'requires_payment_method' => [
            PaymentState::RequiresConfirmation,
            PaymentState::Processing,
            // A second card, offered after the first was refused. It settles
            // in one call when the provider confirms synchronously, and is
            // challenged when the issuer wants the customer — the same two
            // answers any first attempt gets, which is what "the intent is
            // still alive" means.
            PaymentState::Succeeded,
            PaymentState::RequiresAction,
            PaymentState::Canceled,
            // Straight to failed: a first attempt refused before confirmation
            // (an unusable card) never reaches processing.
            PaymentState::Failed,
            PaymentState::Unknown,
        ],
        'requires_confirmation' => [
            PaymentState::RequiresAction,
            // The card was refused at confirmation and the customer can offer
            // another one. Not `failed`: the intent is alive, and calling it
            // failed here would throw away a payment still worth completing.
            PaymentState::RequiresPaymentMethod,
            PaymentState::Processing,
            // Straight to settled: a provider that confirms synchronously
            // answers one call with the finished payment. The diagram in
            // specifikáció 12.2 draws the longest path, not the only one, and
            // refusing this arrow would turn every successful card payment
            // into a forbidden transition.
            PaymentState::Succeeded,
            PaymentState::Canceled,
            PaymentState::Failed,
            PaymentState::Unknown,
        ],
        'requires_action' => [
            PaymentState::Processing,
            PaymentState::Unknown,
            PaymentState::Succeeded,
            PaymentState::Canceled,
            PaymentState::Failed,
            // Back to gathering: the customer abandoned the challenge and
            // chose another card. The attempt is recorded either way.
            PaymentState::RequiresPaymentMethod,
        ],
        'processing' => [
            PaymentState::Succeeded,
            PaymentState::Failed,
            PaymentState::Canceled,
            // The issuer asked for the customer after all, which happens on a
            // MIT the bank decides to challenge.
            PaymentState::RequiresAction,
            PaymentState::Unknown,
        ],
        // Every way out of not knowing, and they all come from asking the
        // provider rather than from anything happening here.
        'unknown' => [
            PaymentState::Succeeded,
            PaymentState::Failed,
            PaymentState::Canceled,
            PaymentState::Processing,
            PaymentState::RequiresAction,
            PaymentState::RequiresPaymentMethod,
        ],
        // Final. Dunning opens a new payment rather than reviving one, so the
        // record of what was tried stays legible.
        'succeeded' => [],
        'failed' => [],
        'canceled' => [],
    ];

    public function allows(PaymentState $from, PaymentState $to): bool
    {
        return in_array($to, self::ALLOWED[$from->value], true);
    }

    public function assert(PaymentState $from, PaymentState $to, string $reason): void
    {
        if (! $this->allows($from, $to)) {
            throw ForbiddenPaymentTransition::between($from, $to, $reason);
        }
    }
}
