<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use RuntimeException;

/**
 * A gateway call that did not happen, raised where returning nothing would
 * read as success.
 *
 * Used where the operation has no result object to carry a failure code —
 * detaching a payment method being the case that matters. Swallowing the
 * provider's error there is how a card flagged as stolen stays on file: the
 * caller sees a void return, believes the token is gone, and the next renewal
 * charges it.
 */
final class GatewayCallFailed extends RuntimeException
{
    private function __construct(string $message, public readonly GatewayFailure $failure)
    {
        parent::__construct($message);
    }

    /**
     * We asked and got no answer we could read.
     *
     * Distinct from `because()`: there the provider decided and refused, here
     * it did not decide at all. The caller is usually a webhook processor, and
     * the difference is whether waiting helps — which is why the failure
     * carried is the retryable one.
     */
    public static function unanswered(string $question): self
    {
        return new self(
            "The gateway would not say {$question}. Recording a state now would be inventing one, "
            .'and a state is read as the provider\'s word.',
            GatewayFailure::TemporarilyUnavailable,
        );
    }

    public static function because(string $operation, GatewayFailure $failure): self
    {
        return new self(
            "The gateway refused to {$operation} ({$failure->value}). Reporting success would leave the "
            .'caller believing something happened that did not.',
            // Carried, not only described: on the detach path the caller has
            // to tell a transient 500 (retry) from a rejected request
            // (escalate), and deciding that by matching on a message is not
            // deciding.
            $failure,
        );
    }
}
