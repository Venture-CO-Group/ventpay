<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * ventPay's closed list of dispute reasons — never the provider's code or free text (ADR 0012 13.).
 */
enum DisputeReasonCode: string
{
    case Fraudulent = 'fraudulent';
    case NotReceived = 'not_received';
    case NotAsDescribed = 'not_as_described';
    case Duplicate = 'duplicate';
    case Canceled = 'canceled';
    case CreditNotProcessed = 'credit_not_processed';
    case Unrecognized = 'unrecognized';
    case Other = 'other';
}
