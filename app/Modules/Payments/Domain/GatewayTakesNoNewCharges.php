<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A new charge or a new card on a gateway account the owner switched off
 * (HUMAN-QUEUE #71 b). A conflict, not an error: the request is fine, the
 * account is not taking new money — and retrying will not change that until
 * somebody switches it back on.
 */
final class GatewayTakesNoNewCharges extends RuntimeException implements Conflict
{
    public static function for(string $provider): self
    {
        return new self("The {$provider} gateway account is switched off for new charges.");
    }

    public function problemType(): string
    {
        return 'gateway-takes-no-new-charges';
    }
}
