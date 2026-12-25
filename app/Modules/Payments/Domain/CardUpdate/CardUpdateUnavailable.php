<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\CardUpdate;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * No card update link for this subscription: it never started (still waiting
 * for its first card, which is the checkout's job), or the tenant has left.
 */
final class CardUpdateUnavailable extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('This subscription takes no card update link: it is still waiting for its first card, or it expired before it began.');
    }

    public function problemType(): string
    {
        return 'card-update-unavailable';
    }
}
