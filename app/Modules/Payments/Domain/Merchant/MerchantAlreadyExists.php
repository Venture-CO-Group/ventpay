<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

final class MerchantAlreadyExists extends RuntimeException implements Conflict
{
    public static function forReference(): self
    {
        // The reference itself is not echoed: it travels to logs and reports.
        return new self('A merchant with this external_ref already exists in this world.');
    }

    public function problemType(): string
    {
        return 'merchant-already-exists';
    }
}
