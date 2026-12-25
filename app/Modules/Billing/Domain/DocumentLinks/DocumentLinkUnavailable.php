<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * No document link for this billing document: it is still a draft (nothing
 * has been issued to show), or the tenant has left.
 */
final class DocumentLinkUnavailable extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('This document takes no public link: it is still a draft, or the tenant has left.');
    }

    public function problemType(): string
    {
        return 'document-link-unavailable';
    }
}
