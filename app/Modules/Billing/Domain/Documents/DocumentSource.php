<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

/**
 * What a billing document bills (M6.4b).
 *
 * A subscription's period, or a one-off token package. The ledger books the
 * two differently — revenue against a liability — so the source travels with
 * the document's events as `ledger_scope`.
 */
enum DocumentSource: string
{
    case Subscription = 'subscription';

    case TokenPackage = 'token_package';
}
