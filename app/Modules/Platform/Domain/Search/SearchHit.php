<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Search;

/**
 * One search result, in the shape every module's search Query returns
 * (ADR 0010): what it is, which one, and two lines to recognise it by.
 *
 * `type` names the SCREEN the hit opens (`customer`, `payment`, `document`),
 * not the table it was found in — a card's last four digits find a
 * `customer`, a fiscal number finds a `document`. Nothing PSP-specific and no
 * card number ever goes in `label` or `sublabel`.
 */
final readonly class SearchHit
{
    public function __construct(
        public string $type,
        public string $id,
        public string $label,
        public ?string $sublabel = null,
    ) {}
}
