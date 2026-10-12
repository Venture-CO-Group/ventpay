<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

/**
 * What the Null invoicer would have sent to the invoicing provider, kept in
 * ventPay so test mode can be checked: issuer, VAT treatment, amounts. Never
 * a fiscal document, and never the buyer's name or address.
 */
interface InvoicePreviews
{
    /**
     * Idempotent on (kind, external id): the same issuance stores one preview.
     *
     * @param  array<string, mixed>  $payload
     */
    public function record(string $externalId, string $nullLabel, string $kind, string $documentReference, array $payload): void;

    /**
     * The current tenant's newest previews.
     *
     * @return list<array<string, mixed>>
     */
    public function latest(int $limit): array;
}
