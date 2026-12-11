<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

/**
 * What the merchant does — the adapter maps it to the provider's merchant
 * category (MCC). A closed list: a free-text category would be the provider's
 * vocabulary, or nobody's.
 */
enum BusinessCategory: string
{
    case HairSalon = 'hair_salon';
    case BeautySalon = 'beauty_salon';
    case Barber = 'barber';
    case NailSalon = 'nail_salon';
    case Massage = 'massage';
    case Spa = 'spa';
    case Fitness = 'fitness';
    case HealthPractitioner = 'health_practitioner';
    case OtherPersonalService = 'other_personal_service';
}
