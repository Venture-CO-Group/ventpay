<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

/** What `/v1` says of a document: three words; `abandoned` is a failure to the consumer. */
enum MerchantFiscalStatus: string
{
    case Pending = 'pending';
    case Issued = 'issued';
    case Failed = 'failed';

    public static function fromState(string $state): self
    {
        return match ($state) {
            'issued' => self::Issued,
            'failed', 'abandoned' => self::Failed,
            default => self::Pending,
        };
    }
}
