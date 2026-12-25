<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\CardUpdate;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/** The Idempotency-Key of a card update link, used again with another body. */
final class CardUpdateLinkKeyReused extends DomainException implements Unprocessable
{
    public static function make(): self
    {
        return new self('This Idempotency-Key was used for a different card update link.');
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
