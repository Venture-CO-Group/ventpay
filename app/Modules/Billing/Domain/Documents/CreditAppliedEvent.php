<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use Ramsey\Uuid\Uuid;

/**
 * `billing_document.credit_applied` (HUMAN-QUEUE #93 (b)): the customer's own
 * credit settled part or all of a document — 2400 D / 1200 K. One per document,
 * at finalisation; deterministic, so a replay after the outbox row is pruned
 * books nothing twice.
 */
final class CreditAppliedEvent
{
    public const NAME = 'billing_document.credit_applied';

    private const NAMESPACE = '6f1d3c9e-2a47-4f0b-9b8e-5c2d7a1e4f60';

    public static function idFor(string $documentId): string
    {
        return Uuid::uuid5(self::NAMESPACE, $documentId)->toString();
    }
}
