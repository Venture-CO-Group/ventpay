<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The document is issued and numbered; its file has not been archived yet —
 * an ordinary state (spec 13.4: the PDF is a separate download that can fail
 * on its own and is fetched again). A 409, so a consumer app retries later
 * rather than reading "no such invoice".
 */
final class InvoicePdfNotReady extends RuntimeException implements Conflict
{
    public static function create(): self
    {
        return new self('The invoice is issued, but its PDF has not been archived yet.');
    }

    public function problemType(): string
    {
        return 'invoice-pdf-not-ready';
    }
}
