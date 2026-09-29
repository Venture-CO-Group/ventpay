<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use Closure;
use RuntimeException;

/**
 * A document archive that does what the test tells it to.
 *
 * Stands in for the driver ventVault does not have yet: `DocumentArchiveFactory`
 * refuses the 'ventvault' name outright (its `/v1` API has zero routes today),
 * so `ventpay:archive-pending-to-vault`'s own logic — read the old file from
 * `PendingVaultArchive`, store it at the configured `DocumentArchive`, repoint
 * the row, discard the old copy — can only be exercised against a double bound
 * directly in the container (`app()->instance(DocumentArchive::class, …)`),
 * never against the real factory.
 */
final class ScriptedDocumentArchive implements DocumentArchive
{
    /** @var list<array{id: string, bytes: string}> */
    public array $stored = [];

    public int $storeCalls = 0;

    /** @var (Closure(string, PdfResult): string)|null */
    private readonly ?Closure $onStore;

    /**
     * @param  (Closure(string, PdfResult): string)|null  $onStore  by default,
     *                                                              a deterministic reference derived from the fiscal document id
     */
    public function __construct(?Closure $onStore = null)
    {
        $this->onStore = $onStore;
    }

    public function store(string $fiscalDocumentId, PdfResult $pdf): string
    {
        $this->storeCalls++;
        $this->stored[] = ['id' => $fiscalDocumentId, 'bytes' => $pdf->bytes];

        return $this->onStore === null
            ? 'ventvault/'.$fiscalDocumentId.'.pdf'
            : ($this->onStore)($fiscalDocumentId, $pdf);
    }

    public function retrieve(string $reference): PdfResult
    {
        // No test needs this double to answer a read: the command only ever
        // stores INTO the configured archive, never reads back from it.
        throw new RuntimeException('ScriptedDocumentArchive cannot retrieve() — no test scripted an answer.');
    }

    public function discard(string $reference): void
    {
        // Nothing to do: the double never persists bytes anywhere a discard
        // could reach, so there is nothing to remove.
    }
}
