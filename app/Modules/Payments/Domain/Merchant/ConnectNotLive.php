<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The live world without CONNECT_LIVE (ADR 0012 10.): refused at run time,
 * where the operation is — not at boot, because the platform's live key is
 * also the subscriptions' key, and a boot failure would stop those too.
 */
final class ConnectNotLive extends RuntimeException implements Conflict
{
    public static function of(string $operation): self
    {
        return new self("Merchant {$operation} in the live world needs CONNECT_LIVE, which is off. Turning it on is a human decision (HUMAN-QUEUE #151).");
    }

    public function problemType(): string
    {
        return 'connect-not-live';
    }
}
