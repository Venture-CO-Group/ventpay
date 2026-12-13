<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/**
 * ventSSO refused a membership write. The message is the code, never the body:
 * a body can carry an address, and an exception message ends up in logs.
 */
final class MembershipRefused extends RuntimeException
{
    public function __construct(public readonly MembershipRefusal $refusal, public readonly ?int $retryAfter = null)
    {
        parent::__construct($refusal->value);
    }
}
