<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * What a guest's payment is for (ADR 0012): a deposit, the balance, the full price up front, or the fee for a missed appointment.
 */
enum MerchantPaymentPurpose: string
{
    case Deposit = 'deposit';
    case Balance = 'balance';
    case Full = 'full';
    case Pass = 'pass';
}
