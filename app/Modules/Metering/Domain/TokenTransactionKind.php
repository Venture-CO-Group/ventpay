<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

/**
 * What moved a wallet's balance — the `token_transactions_kind_allowed`
 * CHECK's values, tied to it by a contract test.
 */
enum TokenTransactionKind: string
{
    case Purchase = 'purchase';
    case Consumption = 'consumption';
    case Expiry = 'expiry';
    case Adjustment = 'adjustment';
    case Refund = 'refund';
    // A marker left where older history was folded (M6.6d); always zero.
    case Opening = 'opening';
}
