<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Statement;

use App\Modules\Reporting\Domain\Accounting\ReportMeta;

/** Every currency's statement for one period, with what the outputs must say about themselves. */
final readonly class StatementBundle
{
    /**
     * @param  list<CurrencyStatement>  $statements  by currency code
     */
    public function __construct(
        public ReportMeta $meta,
        public array $statements,
        /** Entries in the window the horizon is still withholding: read again later. */
        public bool $withheld,
    ) {}

    public function forCurrency(string $code): ?CurrencyStatement
    {
        foreach ($this->statements as $statement) {
            if ($statement->currency->code === $code) {
                return $statement;
            }
        }

        return null;
    }
}
