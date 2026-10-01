<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A step was asked for out of order — a setup in `scoped` asked to register a
 * webhook endpoint before a service client exists, or a `completed` setup
 * asked to abandon.
 */
final class InvalidTransition extends RuntimeException implements Conflict
{
    public static function between(SetupState $from, SetupState $to): self
    {
        return new self("An integration setup in '{$from->value}' cannot move to '{$to->value}'.");
    }

    public function problemType(): string
    {
        return 'integration-setup-invalid-transition';
    }
}
