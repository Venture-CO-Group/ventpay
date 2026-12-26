<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use Illuminate\Support\Carbon;

/**
 * One line of the fiscal document register: what the invoicer issued, under
 * the invoicer's own serial number.
 *
 * The number is STORED, never composed here (6th prohibition). `isFiscal` is
 * false for what a test-mode or null invoicer issued — shown, and marked,
 * because a register that hides a non-fiscal number is as misleading as one
 * that presents it as an invoice.
 */
final readonly class FiscalRegisterRow
{
    public function __construct(
        public string $number,
        public FiscalDocumentKind $kind,
        public Carbon $issuedAt,
        public string $billingDocumentId,
        public bool $isFiscal,
    ) {}
}
