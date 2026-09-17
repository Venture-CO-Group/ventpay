<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\LedgerExport;
use Illuminate\Support\Carbon;

/**
 * The journal, paged, read-only (specifikáció 18.1).
 */
interface LedgerReport
{
    public function page(?string $cursor, int $limit, ?Carbon $from = null, ?Carbon $to = null): LedgerExport;
}
