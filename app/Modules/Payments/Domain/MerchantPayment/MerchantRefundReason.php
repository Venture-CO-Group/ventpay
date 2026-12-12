<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * Why a merchant refund is given, in ventPay's closed list (the `/v1`
 * vocabulary) — the adapter maps it to the provider's own.
 */
enum MerchantRefundReason: string
{
    case CustomerRequest = 'customer_request';
    case Duplicate = 'duplicate';
    case SuspectedFraud = 'suspected_fraud';
    case AppointmentCanceledByMerchant = 'appointment_canceled_by_merchant';
}
