<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/**
 * A merchant's fiscal document as `/v1` shows it: no provider name, no
 * provider handle — the number is the invoicer's own serial, stored.
 */
final readonly class MerchantFiscalDocumentView
{
    public function __construct(
        public string $id,
        public string $merchantPaymentId,
        public string $merchantId,
        public MerchantFiscalKind $kind,
        public MerchantFiscalStatus $status,
        public ?string $number,
        public ?DateTimeImmutable $issuedAt,
        public Money $total,
        public ?MerchantFiscalFailure $errorCode,
        public bool $pdfAvailable,
    ) {}
}
