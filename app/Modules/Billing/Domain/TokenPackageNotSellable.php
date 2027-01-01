<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A token package that is not on sale: a draft can still change under the
 * order, and one taken off sale is not offered again.
 */
final class TokenPackageNotSellable extends RuntimeException implements Conflict
{
    public static function of(string $packageId): self
    {
        return new self("Token package {$packageId} is not on sale.");
    }

    public static function currency(string $packageId, string $currency): self
    {
        // The emitter's own refusal, beside the catalogue's: the ledger's
        // release of the liability is built for these currencies (M6.14).
        return new self("Token package {$packageId} is priced in {$currency}; packages are sold in ".implode(' or ', TokenPackages::CURRENCIES).'.');
    }

    public function problemType(): string
    {
        return 'token-package-not-sellable';
    }
}
