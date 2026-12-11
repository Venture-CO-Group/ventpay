<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

/**
 * The merchant's legal form, as the consuming app knows it. `sole_proprietor`
 * is the Hungarian egyéni vállalkozó; the adapter maps it onto the provider's
 * business type.
 */
enum LegalForm: string
{
    case Individual = 'individual';
    case SoleProprietor = 'sole_proprietor';
    case Company = 'company';
    case NonProfit = 'non_profit';
}
