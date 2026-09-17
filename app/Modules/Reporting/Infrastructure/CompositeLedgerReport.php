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
        // One horizon for all three questions. Asked separately they each take
        // their own snapshot, and an entry committing between two of them
        // lands in the balance while missing from the pages — which defeats the
        // reason the balance is repeated on every page.
        $settledBelow = $this->journal->settledBelow();

        return new LedgerExport(
            page: $this->journal->page($cursor, $limit, $from, $to, $settledBelow),
            trialBalance: $this->journal->trialBalance($from, $to, $settledBelow),
            withheld: $this->journal->withheld($from, $to, $settledBelow),
            provisional: ! $this->ledger->isAuthoritative(),
        );
    }
}
