<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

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

    public function problemType(): string
    {
        return 'token-package-not-sellable';
    }
}
