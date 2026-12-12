<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Payments\Domain\Gateway\GatewayFailure;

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

    /**
     * The provider's failure, in the closed `/v1` vocabulary. A stolen or
     * fraud-flagged card is a decline to the guest, never more.
     */
    public static function fromGateway(?GatewayFailure $failure): self
    {
        return match ($failure) {
            GatewayFailure::InsufficientFunds => self::InsufficientFunds,
            GatewayFailure::AuthenticationRequired => self::AuthenticationFailed,
            GatewayFailure::TemporarilyUnavailable => self::ProcessingError,
            GatewayFailure::Declined, GatewayFailure::CardStolen, GatewayFailure::Fraudulent,
            GatewayFailure::IssuerBlocked, GatewayFailure::CardUnusable, GatewayFailure::CardDetailsWrong => self::CardDeclined,
            default => self::Other,
        };
    }
}
