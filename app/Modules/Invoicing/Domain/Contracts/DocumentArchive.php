<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\Invoicing\PdfResult;

/**
 * Where an issued document's PDF is kept (specifikáció 13.4).
 *
 * An interface because the real owner of this capability is ventVault, and
 * ventPay must not build a second one — "one capability, one owner". What is
 * here until ventVault is wired up is a placeholder that says so.
 */
interface DocumentArchive
{
    /**
     * MUST be idempotent per (tenant, $fiscalDocumentId): calling this again
     * for the same tenant and the same id — whether an earlier call
     * succeeded, timed out, or the caller simply could not tell — answers
     * with the SAME reference and does not create a second object at the
     * archive. `ventpay:archive-pending-to-vault` (M6.6e) retries a store()
     * whose readback verification failed on exactly this guarantee; an
     * adapter that instead created a new object every time would leave a
     * retry piling up copies of the same document (HUMAN-QUEUE #100).
     *
     * @return string a reference the fiscal document can store — not a path a
     *                caller should open, because where the bytes live is this
     *                interface's business and will change when ventVault lands
     */
    public function store(string $fiscalDocumentId, PdfResult $pdf): string;

    /**
     * Reads back a document this archive itself handed a reference out for,
     * to the tenant bound now (M6.7 — moving a file to a later archive has to
     * read it from the earlier one first). Same refusal as discard(): a
     * reference this archive did not hand out, or one for another tenant, is
     * refused, never guessed at.
     */
    public function retrieve(string $reference): PdfResult;

    /**
     * Removes an archived document whose retention has run out (M6.6b;
     * HUMAN-QUEUE #12, #50). Only ever a reference this archive handed out,
     * for the tenant bound now — anything else is refused, never guessed at.
     */
    public function discard(string $reference): void;
}
