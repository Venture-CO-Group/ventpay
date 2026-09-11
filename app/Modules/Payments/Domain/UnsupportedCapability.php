<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain;

use RuntimeException;

/**
 * The gateway cannot do what was asked.
 *
 * Specifikáció 12.1: the core never assumes a capability. An adapter that
 * lacks one says so, and the calling branch handles it — which is what lets a
 * gateway without recurring payments be added without touching the core.
 */
final class UnsupportedCapability extends RuntimeException
{
    public static function of(string $capability): self
    {
        return new self("This gateway does not support '{$capability}'.");
    }
}
