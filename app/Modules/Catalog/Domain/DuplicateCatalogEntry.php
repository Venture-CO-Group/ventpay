<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * That key is taken.
 *
 * A unique violation surfacing as a 500 tells the caller to retry something
 * that can never work; a 409 tells them the plan already exists.
 */
final class DuplicateCatalogEntry extends RuntimeException implements Conflict
{
    public static function plan(string $key): self
    {
        return new self("A plan with the key '{$key}' already exists for this product.");
    }

    public static function planVersion(int $version): self
    {
        return new self("Version {$version} of this plan is already being drafted.");
    }

    public static function coupon(string $code): self
    {
        return new self("A coupon with the code '{$code}' already exists.");
    }

    public function problemType(): string
    {
        return 'duplicate-catalog-entry';
    }
}
