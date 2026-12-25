<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

/**
 * A document link just issued. The address carries the token and is handed
 * out once (ADR 0007): a retry under the same key finds the same link with
 * `url` null.
 */
final readonly class IssuedDocumentLink
{
    public function __construct(
        public DocumentLinkView $link,
        public ?string $url,
    ) {}
}
