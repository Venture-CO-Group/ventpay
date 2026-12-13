<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/**
 * Membership cannot be written or read now: ventPay is not wired to the
 * ventSSO member API (null driver), or ventSSO could not be reached, or
 * refused ventPay's own credentials. Not a refusal of the CHANGE — for that
 * see `MembershipRefused`. The message never carries a body, a token or a secret.
 */
final class MembershipAdminUnavailable extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self("ventSSO member API unavailable: {$reason}.");
    }
}
