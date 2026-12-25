<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

use RuntimeException;

/** The linked document has no PDF to give yet: not issued, or not archived. */
final class DocumentPdfUnavailable extends RuntimeException
{
    public static function make(): self
    {
        return new self('The document has no PDF yet.');
    }
}
