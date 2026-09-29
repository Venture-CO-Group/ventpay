<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Closure;
use RuntimeException;

/**
 * A document archive that does what the test tells it to.
 *
 * Stands in for the driver ventVault does not have yet: `DocumentArchiveFactory`
 * refuses the 'ventvault' name outright (its `/v1` API has zero routes today),
 * so `ventpay:archive-pending-to-vault`'s own logic — read the old file from
 * `PendingVaultArchive`, store it at the configured `DocumentArchive`, verify
 * the readback, repoint the row, discard the old copy — can only be exercised
 * against a double bound directly in the container
 * (`app()->instance(DocumentArchive::class, …)`), never against the real
 * factory.
 *
 * store() is idempotent per fiscal document id by default, exactly like
 * `DocumentArchive::store()`'s own docblock requires: a second call for an id
 * already stored answers with the SAME reference and does not add a second
 * entry to $stored — a test asserting "no second object" reads $stored, not
 * $storeCalls, which counts every call including repeats.
 *
 * retrieve() answers with what was actually passed to store() for that
 * reference by default, so the command's own readback verification passes
 * without a test having to script it — $onRetrieve exists for the one test
 * that needs the readback to LIE.
 */
final class ScriptedDocumentArchive implements DocumentArchive
{
    /** @var list<array{id: string, bytes: string, tenant: ?string}> */
    public array $stored = [];

    public int $storeCalls = 0;

    public int $discardCalls = 0;

    /** @var list<string> */
    public array $discardedReferences = [];

    /** @var array<string, string> reference => bytes, what a real archive would hold */
    private array $bytesByReference = [];

    /** @var array<string, string> fiscal document id => reference, the idempotency memo */
    private array $referencesByFiscalId = [];

    /** @var (Closure(string, PdfResult): string)|null */
    private readonly ?Closure $onStore;

    /** @var (Closure(string): PdfResult)|null */
    private readonly ?Closure $onRetrieve;

    /** @var (Closure(string): void)|null */
    private readonly ?Closure $onDiscard;

    /**
     * @param  (Closure(string, PdfResult): string)|null  $onStore  by default,
     *                                                              a deterministic reference derived from the fiscal document id
     * @param  (Closure(string): PdfResult)|null  $onRetrieve  by default, the
     *                                                         bytes this double itself was given at store()
     * @param  (Closure(string): void)|null  $onDiscard  by default, nothing —
     *                                                   set this to make a discard() fail
     */
    public function __construct(?Closure $onStore = null, ?Closure $onRetrieve = null, ?Closure $onDiscard = null)
    {
        $this->onStore = $onStore;
        $this->onRetrieve = $onRetrieve;
        $this->onDiscard = $onDiscard;
    }

    public function store(string $fiscalDocumentId, PdfResult $pdf): string
    {
        $this->storeCalls++;

        if (isset($this->referencesByFiscalId[$fiscalDocumentId])) {
            // DocumentArchive::store()'s own contract: idempotent per id —
            // the same reference back, no second object.
            return $this->referencesByFiscalId[$fiscalDocumentId];
        }

        $this->stored[] = [
            'id' => $fiscalDocumentId,
            'bytes' => $pdf->bytes,
            // Which tenant was bound AT STORE TIME — a tenant-isolation test
            // asserting on this catches a leak the row count alone would not:
            // two tenants' documents landing under the wrong one but in the
            // right total.
            'tenant' => app(TenantContext::class)->has() ? app(TenantContext::class)->id() : null,
        ];

        $reference = $this->onStore === null
            ? 'ventvault/'.$fiscalDocumentId.'.pdf'
            : ($this->onStore)($fiscalDocumentId, $pdf);

        $this->referencesByFiscalId[$fiscalDocumentId] = $reference;
        $this->bytesByReference[$reference] = $pdf->bytes;

        return $reference;
    }

    public function retrieve(string $reference): PdfResult
    {
        if ($this->onRetrieve !== null) {
            return ($this->onRetrieve)($reference);
        }

        if (! array_key_exists($reference, $this->bytesByReference)) {
            throw new RuntimeException("ScriptedDocumentArchive has nothing stored at '{$reference}'.");
        }

        return new PdfResult($this->bytesByReference[$reference]);
    }

    public function discard(string $reference): void
    {
        $this->discardCalls++;
        $this->discardedReferences[] = $reference;

        if ($this->onDiscard !== null) {
            ($this->onDiscard)($reference);
        }

        unset($this->bytesByReference[$reference]);
    }
}
