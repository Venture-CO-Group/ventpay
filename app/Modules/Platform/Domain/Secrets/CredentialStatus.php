<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Secrets;

use Illuminate\Support\Carbon;

/**
 * What the admin may know of an account's credential (ADR 0014 "write-only"):
 * where it comes from, whether a stored one is set, when and by whom it was last
 * changed. No value, hash, prefix, last characters or length — none is kept.
 */
final readonly class CredentialStatus
{
    public function __construct(
        public string $source,
        public bool $set,
        public ?Carbon $setAt = null,
        public ?string $setBy = null,
    ) {}
}
