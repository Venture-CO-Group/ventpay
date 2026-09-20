<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/** A full reversal of an issued document (specifikáció 13.3). */
final readonly class StornoRequest
{
    public function __construct(
        /** The fiscal number being cancelled — the provider's, never ours. */
        public string $number,
        public string $reason,
        /**
         * OUR name for the operation, so a query-back after a timeout has
         * something to search on.
         *
         * Added because it was missing: the storno body carried neither this
         * nor the key, so the retry path looked for a reference the provider
         * had never seen, found nothing, and cancelled the invoice a second
         * time.
         */
        public string $documentReference,
        public string $idempotencyKey,
    ) {}
}
