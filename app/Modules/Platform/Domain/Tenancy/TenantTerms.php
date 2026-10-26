<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

/**
 * A tenant's own Terms of Service (owner decision D5, 2026-10-26): where they
 * are, which version, and the acceptance sentence — `:url` and `:version` in
 * it are filled in; null means the default (Hungarian) sentence.
 */
final readonly class TenantTerms
{
    public function __construct(
        public string $url,
        public string $version,
        public ?string $acceptanceText = null,
    ) {}
}
