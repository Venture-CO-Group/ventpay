<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/**
 * What an invoice is in the supply's life (Connect V7b): an ordinary one, an
 * advance invoice (előlegszámla) asked for at the payment, or the final
 * invoice (végszámla) that states the whole price and deducts the advance.
 */
enum InvoiceRole: string
{
    case Standard = 'standard';
    case Advance = 'advance';
    case Final = 'final';
}
