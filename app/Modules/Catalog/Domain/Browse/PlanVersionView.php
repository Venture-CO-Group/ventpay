<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

use Illuminate\Support\Carbon;

/**
 * One version of a plan with everything under it. A published version is
 * frozen: these rows cannot change any more.
 */
final readonly class PlanVersionView
{
    /**
     * @param  list<PriceView>  $prices
     * @param  list<FeatureLimit>  $features
     */
    public function __construct(
        public string $id,
        public int $version,
        public ?Carbon $publishedAt,
        public ?Carbon $effectiveFrom,
        public array $prices,
        public array $features,
    ) {}

    public function isPublished(): bool
    {
        return $this->publishedAt !== null;
    }
}
