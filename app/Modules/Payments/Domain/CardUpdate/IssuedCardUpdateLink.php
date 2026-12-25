<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\CardUpdate;

/**
 * A card update link just issued. The address carries the token and is
 * handed out once (ADR 0007): a retry under the same key finds the same link
 * with `url` null.
 */
final readonly class IssuedCardUpdateLink
{
    public function __construct(
        public CardUpdateLinkView $link,
        public ?string $url,
    ) {}
}
