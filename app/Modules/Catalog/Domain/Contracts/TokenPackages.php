<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Contracts;

use App\Modules\Catalog\Domain\TokenPackagePage;
use App\Modules\Catalog\Domain\TokenPackageRef;
use App\Modules\Platform\Domain\Money\Money;

/**
 * Token packages: what a customer buys tokens in (M6.4b, specifikáció 17).
 *
 * The Billing module orders from here — a published, active package and its
 * price — and never reads the catalogue's tables.
 */
interface TokenPackages
{
    /** The kinds the Tax module is asked for (TaxContext). Kinds, never rates. */
    public const RATE_KINDS = ['standard', 'reduced', 'zero', 'exempt'];

    /**
     * What tokens are sold in (M6.14). A package has one price, in one of
     * these; the same tokens in two currencies are two packages.
     *
     * @var list<string>
     */
    public const CURRENCIES = ['HUF', 'EUR'];

    /**
     * A draft package with its one price, in one of `CURRENCIES`.
     *
     * The product's first package fixes the tax rate kind every later package
     * of that product is sold at.
     */
    public function create(
        string $productKey,
        string $key,
        string $name,
        int $tokenCount,
        ?int $expiresAfterDays,
        string $taxRateKind,
        Money $price,
    ): TokenPackageRef;

    /** Freezes the package; from here only taking it off sale is allowed. */
    public function publish(string $packageId): TokenPackageRef;

    /** Takes the package off sale. Orders already placed are not touched. */
    public function deactivate(string $packageId): TokenPackageRef;

    /**
     * Throws a draft away — a mistake before publishing. When it was the
     * product's last package, the product's tax rate kind is released with
     * it, so a wrong first kind is not fixed for ever.
     */
    public function discard(string $packageId): void;

    /**
     * One package of the current tenant, whether on sale or not.
     *
     * @throws \InvalidArgumentException when there is no such package
     */
    public function package(string $packageId): TokenPackageRef;

    /**
     * Several packages at once, keyed by id, in two queries — for the list
     * endpoints. Unknown ids are absent from the result.
     *
     * @param  list<string>  $packageIds
     * @return array<string, TokenPackageRef>
     */
    public function packages(array $packageIds): array;

    /**
     * Every package of the tenant, drafts and retired ones too, by key —
     * cursor-paged, for the admin console.
     */
    public function browse(?string $cursor, int $limit): TokenPackagePage;

    public function priceFor(string $packageId, string $currency): Money;
}
