<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use Ramsey\Uuid\Uuid;

/**
 * `billing_document.recovered` (HUMAN-QUEUE #91): money on a written-off claim.
 * Deterministic per payment, so a replay after the outbox row is pruned books
 * nothing twice.
 */
final class RecoveryEvent
{
    public const NAME = 'billing_document.recovered';

    private const NAMESPACE = '0c5b2f7a-9e14-4d63-b8a2-71f4e3c9d508';

    public static function idFor(string $paymentId): string
    {
        return Uuid::uuid5(self::NAMESPACE, $paymentId)->toString();
    }
}
