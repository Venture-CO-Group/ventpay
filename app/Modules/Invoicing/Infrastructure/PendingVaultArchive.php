<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Contracts\Filesystem\Factory as Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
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

    /**
     * Idempotent per (tenant, $fiscalDocumentId) BY CONSTRUCTION: the
     * reference is the path itself, derived only from the tenant and the id,
     * so a second call for the same pair writes the same file at the same
     * path rather than creating a second object — `put()` overwrites, it does
     * not append a sibling.
     */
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

    public function retrieve(string $reference): PdfResult
    {
        $this->assertOwnReference($reference);
        $this->assertSafePath($reference);

        $disk = $this->filesystem->disk('local');

        if (! $disk->exists($reference)) {
            // Not an empty document: an empty PdfResult would read as an
            // archived invoice with nothing in it, rather than as "there is
            // no file here".
            throw new RuntimeException('No archived document at that reference.');
        }

        $bytes = $disk->get($reference);

        if ($bytes === null) {
            // exists() only rules out "not there". A permission change, a
            // file removed between the two calls or an I/O error also
            // returns null here, and `(string) null` would hand back an
            // empty document as though it were the invoice.
            throw new RuntimeException('Could not read the archived document.');
        }

        $pdf = new PdfResult($bytes);

        // What comes off the disk is checked exactly like what goes onto it:
        // a corrupted or truncated write, or a `.pdf` that reads something
        // else back, must not hand a caller a "document" that is not one.
        $this->assertIsPdf($pdf);

        return $pdf;
    }

    public function discard(string $reference): void
    {
        $this->assertOwnReference($reference);
        $this->assertSafePath($reference);

        $disk = $this->filesystem->disk('local');

        // The local disk does not throw (`'throw' => false`): a delete that
        // fails returns false and leaves the file. Marked "gone" regardless,
        // an unencrypted invoice naming its buyer would stay on the volume
        // with nothing pointing at it and nothing to try again.
        if (! $disk->delete($reference) && $disk->exists($reference)) {
            throw new RuntimeException('The archived document could not be removed.');
        }
    }

    /**
     * The one check retrieve() and discard() share: this archive's own
     * shape, for this tenant, and nothing that could climb out of it. A
     * reference from the database is data, and a read or a delete driven by
     * data is exactly where a `..` does damage.
     */
    private function assertOwnReference(string $reference): void
    {
        $prefix = self::PREFIX.'/'.$this->tenants->id().'/';

        if (! str_starts_with($reference, $prefix) || str_contains($reference, '..') || ! str_ends_with($reference, '.pdf')) {
            throw new InvalidArgumentException('Not a reference this archive handed out for this tenant.');
        }
    }

    /**
     * `assertOwnReference()` reasons about the STRING; this reasons about
     * the FILE it names. A reference that is a perfectly ordinary-looking
     * path under this tenant's prefix can still be a symlink — planted by
     * whatever wrote to this disk, not necessarily this class — pointing
     * anywhere the process can read or delete. `retrieve()` and `discard()`
     * would otherwise read or remove whatever is at the OTHER end of it, not
     * the archived document the string claims to name.
     */
    private function assertSafePath(string $reference): void
    {
        $disk = $this->filesystem->disk('local');

        if (! $disk instanceof FilesystemAdapter) {
            // Only the local adapter resolves to a filesystem path at all;
            // every other backend has nothing here for a symlink to escape
            // onto, and there is a real backend to inspect only under the
            // driver this class always asks for.
            return;
        }

        $fullPath = $disk->path($reference);

        if (is_link($fullPath)) {
            throw new InvalidArgumentException('Refusing a symlink where an archived document should be.');
        }

        if (! file_exists($fullPath)) {
            // Nothing further to resolve — a missing target is retrieve()'s
            // or discard()'s own concern, not a traversal question.
            return;
        }

        $tenantRoot = realpath($disk->path(self::PREFIX.'/'.$this->tenants->id()));
        $real = realpath($fullPath);

        if ($tenantRoot === false || $real === false || ! str_starts_with($real, $tenantRoot.DIRECTORY_SEPARATOR)) {
            // A parent directory component turned out to be a symlink, or
            // resolved somewhere the string alone could not show.
            throw new InvalidArgumentException('Refusing a path that resolves outside this archive.');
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
