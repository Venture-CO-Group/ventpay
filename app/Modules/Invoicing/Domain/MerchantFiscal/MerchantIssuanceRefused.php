<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

use RuntimeException;

/** A reason, known before anything is sent, that this document cannot be issued now. */
final class MerchantIssuanceRefused extends RuntimeException
{
    public function __construct(public readonly MerchantFiscalFailure $failure, string $message = '', public readonly bool $inherited = false)
    {
        parent::__construct($message !== '' ? $message : $failure->value);
    }
}
