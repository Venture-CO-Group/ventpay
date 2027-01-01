<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A token package that cannot be created, changed or sold in this state.
 */
final class TokenPackageRejected extends RuntimeException implements Conflict
{
    /**
     * Why, as a code a screen can translate — the sentence is for logs.
     */
    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function mixedRateKind(string $productKey, string $existing, string $requested): self
    {
        // A single-purpose voucher (owner decision, 2026-09-26) needs every
        // token of a wallet to be taxed alike; a second kind would make the
        // package a multi-purpose voucher, and its VAT at sale wrong.
        return new self(
            "The token packages of '{$productKey}' are sold at the '{$existing}' tax rate kind; "
            ."a '{$requested}' package would make its tokens a multi-purpose voucher. Use another product.",
            'mixed_rate_kind',
        );
    }

    public static function duplicate(string $key): self
    {
        return new self("A token package with the key '{$key}' already exists for this product.", 'duplicate');
    }

    public static function published(string $id): self
    {
        return new self("Token package {$id} is published and cannot be changed. Create a new package instead.", 'published');
    }

    public static function noPrice(string $id, ?string $currency = null): self
    {
        return new self('Token package '.$id.' has no '.($currency === null ? '' : $currency.' ').'price.', 'no_price');
    }

    public static function currencyNotSold(string $currency): self
    {
        return new self('Token packages are sold in '.implode(' or ', TokenPackages::CURRENCIES)."; {$currency} is not supported.", 'currency_not_sold');
    }

    public function problemType(): string
    {
        return 'token-package-rejected';
    }
}
