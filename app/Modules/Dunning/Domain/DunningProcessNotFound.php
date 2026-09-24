<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use RuntimeException;

final class DunningProcessNotFound extends RuntimeException
{
    public static function id(string $processId): self
    {
        return new self("No dunning process {$processId} in this tenant.");
    }
}
