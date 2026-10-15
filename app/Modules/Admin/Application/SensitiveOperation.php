<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Money\Money;

/**
 * One human admin money action, as the authorization sees it (ADR 0005).
 * Nothing here is free text: the audit lines built from it carry the
 * operation, the resource, the amount and the evidence — never a reason.
 */
final readonly class SensitiveOperation
{
    public function __construct(
        public SsoIdentity $identity,
        /** e.g. `payment.refund`, `billing_document.credit`. */
        public string $name,
        public string $resourceType,
        public string $resourceId,
        public Money $amount,
        public string $idempotencyKey,
        /** SHA-256 of the canonical request body (`CanonicalBody::hash`). */
        public string $bodyHash,
    ) {}
}
