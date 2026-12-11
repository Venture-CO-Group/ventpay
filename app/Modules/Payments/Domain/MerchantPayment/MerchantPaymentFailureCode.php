<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * ventPay's closed list of why a merchant payment failed — never the provider's code.
 */
enum MerchantPaymentFailureCode: string
{
    case CardDeclined = 'card_declined';
    case InsufficientFunds = 'insufficient_funds';
    case ExpiredCard = 'expired_card';
    case IncorrectCvc = 'incorrect_cvc';
    case AuthenticationFailed = 'authentication_failed';
    case ProcessingError = 'processing_error';
    case Other = 'other';
}
