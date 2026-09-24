<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

/**
 * One account of the chart (specifikáció 14.2). The name is chart data — an
 * accountant's word, stored in Hungarian — not interface text.
 */
final readonly class LedgerAccount
{
    public function __construct(
        public string $code,
        public string $name,
        public LedgerAccountType $type,
        public bool $active,
    ) {}
}
