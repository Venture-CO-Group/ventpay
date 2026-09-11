<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

final readonly class PdfResult
{
    public function __construct(
        public string $bytes,
        public string $contentType = 'application/pdf',
    ) {}
}
