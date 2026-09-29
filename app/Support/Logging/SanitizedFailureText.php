<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Exception;

/**
 * A reduced failure reason, wearing a `Throwable` costume (HUMAN-QUEUE #81
 * a).
 *
 * Every stock failed-job store — Laravel's `FailedJobProviderInterface::
 * log()`, Horizon's `JobRepository::failed()` — declares its exception
 * parameter as `Throwable` (Laravel) or the narrower `Exception` (Horizon),
 * and then does `(string) $exception` internally. `SafeFailedJobProvider`
 * and `SafeHorizonJobRepository` need to hand those methods the ALREADY
 * REDUCED text (`SafeReason::of()` or `EscapeLineBreaks::escape()`), not the
 * real exception whose message or trace may carry a bound value — but a
 * plain string fails the type check both interfaces declare.
 *
 * This class is `Exception` (not merely `Throwable`), so it satisfies both.
 * `__toString()` is the only thing that matters: overridden to return
 * exactly the reduced text, none of the base class's own "Exception:
 * message in file:line\nStack trace:\n#0 {main}" — which would put back the
 * very thing this class exists to keep out, this file's own name and line
 * number standing in for the original failure's.
 */
final class SanitizedFailureText extends Exception
{
    public function __toString(): string
    {
        return $this->getMessage();
    }
}
