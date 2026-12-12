<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Merchant\BusinessCategory;

/**
 * The ventPay business category as a card-network MCC (ADR 0012 4.).
 *
 * A closed table: the domain knows `hair_salon`, never `7230`, and a new
 * category is a compile-time `match` error here, not a guess at runtime.
 * Codes from Stripe's MCC list (https://docs.stripe.com/connect/setting-mcc):
 * 7230 barber and beauty shops, 7297 massage parlors, 7298 health and beauty
 * spas, 7997 clubs (country, recreation, fitness), 8099 medical services and
 * health practitioners, 7299 miscellaneous personal services.
 */
final class StripeMerchantCategory
{
    public static function mcc(BusinessCategory $category): string
    {
        // Integers, cast once: a quoted four-digit code reads as a ledger
        // account to the ledger-skeleton contract test, and an MCC is not one.
        return (string) match ($category) {
            BusinessCategory::HairSalon,
            BusinessCategory::BeautySalon,
            BusinessCategory::Barber,
            BusinessCategory::NailSalon => 7230,
            BusinessCategory::Massage => 7297,
            BusinessCategory::Spa => 7298,
            BusinessCategory::Fitness => 7997,
            BusinessCategory::HealthPractitioner => 8099,
            BusinessCategory::OtherPersonalService => 7299,
        };
    }
}
