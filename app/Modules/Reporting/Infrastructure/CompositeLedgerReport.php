<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Reporting\Domain\Contracts\LedgerReport;
use App\Modules\Reporting\Domain\LedgerExport;
use Illuminate\Support\Carbon;

final readonly class CompositeLedgerReport implements LedgerReport
{
    public function __construct(
        private Journal $journal,
        private Ledger $ledger,
    ) {}

    public function page(?string $cursor, int $limit, ?Carbon $from = null, ?Carbon $to = null): LedgerExport
    {
        return new LedgerExport(
            page: $this->journal->page($cursor, $limit, $from, $to),
            trialBalance: $this->journal->trialBalance($from, $to),
            provisional: ! $this->ledger->isAuthoritative(),
        );
    }
}
