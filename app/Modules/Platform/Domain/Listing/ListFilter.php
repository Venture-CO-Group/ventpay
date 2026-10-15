<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Listing;

use Carbon\CarbonImmutable;

/**
 * What an admin list is narrowed by, beside its state (UI v2 U5).
 *
 * ONE VALUE OBJECT FOR EVERY LIST, because the filter bar is one component
 * and the query string one shape. A list uses the parts that mean something
 * for it and ignores the rest; the admin request validates which parts a
 * given list accepts, so by the time one of these exists it is well formed.
 *
 * DAYS ARE UTC DAYS. `from` is the start of that day and `to` the END of its
 * day (an exclusive boundary at the next midnight), so "to 2026-10-31"
 * includes everything on the 31st. One rule, said here, rather than each
 * list guessing the end of a day.
 *
 * THE SEARCH TEXT NEVER BECOMES SQL. `likePattern()` hands back a
 * `%escaped%` pattern for a bound `ILIKE` parameter, with the wildcard
 * characters of the user's own text neutralised — a `%` typed in the box
 * matches a percent sign, not every row.
 */
final readonly class ListFilter
{
    public function __construct(
        public ?string $search = null,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
        public ?string $currency = null,
        public bool $lowBalance = false,
    ) {}

    public static function none(): self
    {
        return new self;
    }

    public function isEmpty(): bool
    {
        return ($this->search === null || $this->search === '')
            && $this->from === null && $this->to === null
            && $this->currency === null && ! $this->lowBalance;
    }

    /** First instant of the `from` day, as a UTC timestamp literal. */
    public function fromBoundary(): ?string
    {
        return $this->from?->utc()->startOfDay()->format('Y-m-d H:i:sP');
    }

    /** First instant AFTER the `to` day (exclusive). */
    public function toExclusiveBoundary(): ?string
    {
        return $this->to?->utc()->startOfDay()->addDay()->format('Y-m-d H:i:sP');
    }

    public function likePattern(): ?string
    {
        if ($this->search === null || trim($this->search) === '') {
            return null;
        }

        return '%'.addcslashes(trim($this->search), '\\%_').'%';
    }
}
