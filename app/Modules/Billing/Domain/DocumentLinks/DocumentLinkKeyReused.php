<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/** The Idempotency-Key of a document link, used again with another body. */
final class DocumentLinkKeyReused extends DomainException implements Unprocessable
{
    public static function make(): self
    {
        return new self('This Idempotency-Key was used for a different document link.');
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
