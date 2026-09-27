<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Contracts\Filesystem\Factory as Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * The invoice archive, until ventVault exists (specifikáció 13.4).
 *
 * Three decisions, and each of them is about not pretending.
 *
 * The directory is called `ventvault-pending`, so anybody who looks at the
 * volume can see that this is not where these files belong and that they are
 * not encrypted. ventVault's per-object DEK and per-tenant KEK are exactly what
 * is missing here, and a neutral directory name would hide that.
 *
 * Every write logs a warning. A TODO in a comment is read once by whoever wrote
 * it; a warning per invoice is read by whoever is watching the logs, and it
 * stops being noise the day the capability is wired up.
 *
 * And with VENTVAULT_ENABLED on, this refuses rather than falling back. The
 * switch means "these documents are in the vault, encrypted" — writing them to
 * a local disk under that flag would make the claim false, and an eight-year
 * archive is a bad place to start lying.
 */
final readonly class PendingVaultArchive implements DocumentArchive
{
    /** Where the placeholder files go. The name is the TODO. */
    private const PREFIX = 'ventvault-pending';

    public function __construct(
        private Filesystem $filesystem,
        private TenantContext $tenants,
    ) {}

    public function store(string $fiscalDocumentId, PdfResult $pdf): string
    {
        // Before anything is written: without a tenant there is no path that
        // keeps one customer's invoice away from another's.
        $tenantId = $this->tenants->id();

        $this->assertIsPdf($pdf);

        if (Config::get('ventpay.family.ventvault_enabled') === true) {
            throw new RuntimeException(
                'VENTVAULT_ENABLED is on, but ventVault is not wired up yet. The switch promises these '
                .'documents are encrypted in the vault; writing them to a local disk would make that false.'
            );
        }

        // The tenant in the path, not only in the name. The same fiscal
        // document id can exist for two tenants, and one invoice overwriting
        // another's is the kind of thing nobody notices for months.
        $reference = self::PREFIX.'/'.$tenantId.'/'.$fiscalDocumentId.'.pdf';

        $this->filesystem->disk('local')->put($reference, $pdf->bytes);

        Log::warning('An invoice PDF was stored outside ventVault, unencrypted.', [
            'reference' => $reference,
            // Not the bytes and not the customer: this line goes to a log.
            'bytes' => strlen($pdf->bytes),
        ]);

        return $reference;
    }

    public function discard(string $reference): void
    {
        $prefix = self::PREFIX.'/'.$this->tenants->id().'/';

        // This archive's own shape, for this tenant, and nothing that could
        // climb out of it: a reference from the database is data, and a
        // delete driven by data is exactly where a `..` does damage.
        if (! str_starts_with($reference, $prefix) || str_contains($reference, '..') || ! str_ends_with($reference, '.pdf')) {
            throw new InvalidArgumentException('Not a reference this archive handed out for this tenant.');
        }

        $disk = $this->filesystem->disk('local');

        // The local disk does not throw (`'throw' => false`): a delete that
        // fails returns false and leaves the file. Marked "gone" regardless,
        // an unencrypted invoice naming its buyer would stay on the volume
        // with nothing pointing at it and nothing to try again.
        if (! $disk->delete($reference) && $disk->exists($reference)) {
            throw new RuntimeException('The archived document could not be removed.');
        }
    }

    private function assertIsPdf(PdfResult $pdf): void
    {
        if ($pdf->bytes === '') {
            throw new InvalidArgumentException(
                'An empty document is a provider failure, not an invoice. Stored, it would look like one.'
            );
        }

        if (! str_starts_with($pdf->bytes, '%PDF')) {
            // A provider can answer 200 with an error page. Kept for eight
            // years, that is an HTML document filed as an invoice.
            throw new InvalidArgumentException('That is not a PDF, and an invoice archive is not the place to find out.');
        }
    }
}
