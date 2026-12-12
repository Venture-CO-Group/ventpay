<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/**
 * The caller's `Idempotency-Key` already made a payment or refund that is not
 * this request's — another caller's, or another body (V4b review, B1). The
 * same answer the idempotency layer gives for key reuse.
 */
final class RequestKeyReused extends DomainException implements Unprocessable
{
    public static function make(): self
    {
        return new self('This Idempotency-Key was used for a different request on this operation.');
    }

    public function problemType(): string
    {
        return 'idempotency-key-reused';
    }

    public function problemParameters(): array
    {
        return [];
    }
}
