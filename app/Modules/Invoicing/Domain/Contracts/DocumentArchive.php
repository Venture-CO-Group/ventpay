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
     * @return string a reference the fiscal document can store — not a path a
     *                caller should open, because where the bytes live is this
     *                interface's business and will change when ventVault lands
     */
    public function store(string $fiscalDocumentId, PdfResult $pdf): string;
}
