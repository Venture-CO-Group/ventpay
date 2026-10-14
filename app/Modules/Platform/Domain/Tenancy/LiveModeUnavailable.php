<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A write in the live world while real money may not move (ADR 0004 §10).
 * With `PAYMENTS_LIVE` off the live world is read-only and empty; a live
 * client that tries to change it is told so, not quietly served test.
 */
final class LiveModeUnavailable extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('The live mode is not available: live payments are switched off on this deployment.');
    }

    public function problemType(): string
    {
        return 'live-mode-unavailable';
    }
}
