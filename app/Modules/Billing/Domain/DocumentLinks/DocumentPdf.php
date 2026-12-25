<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

/** The issuer's own PDF of a linked document, and the number it is filed under. */
final readonly class DocumentPdf
{
    public function __construct(
        public string $bytes,
        public string $contentType,
        public string $number,
    ) {}
}
