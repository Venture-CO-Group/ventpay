<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/**
 * ventSSO's answer does not satisfy the step-up. The message is the audit
 * cause — a fixed code, never ventSSO's text.
 */
final class StepUpRejected extends RuntimeException
{
    public function __construct(public readonly string $cause)
    {
        parent::__construct($cause);
    }
}
