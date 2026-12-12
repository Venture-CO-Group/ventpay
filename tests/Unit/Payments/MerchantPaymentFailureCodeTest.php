<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentFailureCode;

/*
 * Connect V4a: a szolgáltató hibája a `/v1` zárt listáján — a lopott vagy
 * csalásgyanús kártya a vendégnek egyszerű elutasítás, soha több.
 */
it('minden szolgáltatói hibát a zárt ventPay-listára képez', function (?GatewayFailure $failure, MerchantPaymentFailureCode $expected) {
    expect(MerchantPaymentFailureCode::fromGateway($failure))->toBe($expected);
})->with([
    [GatewayFailure::InsufficientFunds, MerchantPaymentFailureCode::InsufficientFunds],
    [GatewayFailure::AuthenticationRequired, MerchantPaymentFailureCode::AuthenticationFailed],
    [GatewayFailure::TemporarilyUnavailable, MerchantPaymentFailureCode::ProcessingError],
    [GatewayFailure::Declined, MerchantPaymentFailureCode::CardDeclined],
    [GatewayFailure::CardStolen, MerchantPaymentFailureCode::CardDeclined],
    [GatewayFailure::Fraudulent, MerchantPaymentFailureCode::CardDeclined],
    [GatewayFailure::IssuerBlocked, MerchantPaymentFailureCode::CardDeclined],
    [GatewayFailure::CardUnusable, MerchantPaymentFailureCode::CardDeclined],
    [GatewayFailure::CardDetailsWrong, MerchantPaymentFailureCode::CardDeclined],
    [GatewayFailure::RequestRejected, MerchantPaymentFailureCode::Other],
    [GatewayFailure::Unknown, MerchantPaymentFailureCode::Other],
    [null, MerchantPaymentFailureCode::Other],
]);
