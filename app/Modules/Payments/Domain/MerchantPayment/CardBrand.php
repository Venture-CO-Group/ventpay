<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * ventPay's closed list of card brands, from the provider's read-back object only.
 */
enum CardBrand: string
{
    case Visa = 'visa';
    case Mastercard = 'mastercard';
    case Amex = 'amex';
    case Jcb = 'jcb';
    case Unionpay = 'unionpay';
    case Diners = 'diners';
    case Discover = 'discover';
    case Other = 'other';
}
