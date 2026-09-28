<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

/**
 * One page of token packages, drafts included, by key.
 */
final readonly class TokenPackagePage
{
    /**
     * @param  list<TokenPackageRef>  $packages
     */
    public function __construct(
        public array $packages,
        public ?string $nextCursor,
    ) {}
}
