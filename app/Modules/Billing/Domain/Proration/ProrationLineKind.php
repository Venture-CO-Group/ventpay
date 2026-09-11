<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Proration;

/**
 * Specifikáció 10.3: proration is two line types, never one.
 */
enum ProrationLineKind: string
{
    case Credit = 'proration_credit';
    case Charge = 'proration_debit';
}
