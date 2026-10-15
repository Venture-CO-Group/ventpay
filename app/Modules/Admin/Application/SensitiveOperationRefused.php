<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use RuntimeException;

/**
 * An admin money action refused before anything moved: over the limit, no
 * step-up, no rate. The code is the screen's key and the problem type's tail
 * (`https://ventpay.app/problems/<code>`); the status is always 403 — the
 * person is known and the answer will not change by asking again.
 */
final class SensitiveOperationRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extensions
     */
    public function __construct(
        public readonly string $problem,
        string $message,
        public readonly array $extensions = [],
        public readonly int $status = 403,
    ) {
        parent::__construct($message);
    }
}
