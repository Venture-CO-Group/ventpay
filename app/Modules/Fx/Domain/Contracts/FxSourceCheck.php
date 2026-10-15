<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain\Contracts;

use App\Modules\Fx\Domain\FxSourceStatus;
use App\Modules\Platform\Domain\ConnectionOutcome;

/**
 * The FX source's panel on the connectors screen (UI v2 U8).
 *
 * The "connection test" for FX never calls the central bank on the request
 * path: it reads the age of the newest stored quotation — the same thing the
 * converter's staleness rule reads.
 */
interface FxSourceCheck
{
    /** Read only: the source and its newest quotation. */
    public function current(): FxSourceStatus;

    /**
     * The test: reads the quotation age and audits that it was run. `finance`
     * or higher.
     */
    public function run(): ConnectionOutcome;
}
