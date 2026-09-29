<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Invoicing\Domain\Contracts\FiscalHealth;
use App\Modules\Invoicing\Domain\Invoicing\MismatchedFiscalDocument;
use App\Modules\Invoicing\Domain\Invoicing\StuckFiscalDocument;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Support\Logging\SafeReason;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The daily fiscal alarm (HUMAN-QUEUE #62 (a)(c)).
 *
 * Two different failures share this command because they share a shape: both
 * are things `DatabaseFiscalIssuance` cannot fix by itself and both need to
 * keep saying so every day until a person acts — a one-time log line at the
 * moment a document was abandoned, or the moment it was issued, already
 * exists and was not enough on its own.
 *
 * (a) STUCK — `failed` or `abandoned` documents of any kind, and `pending`
 * ones past `ventpay.invoicing.stuck_after_hours`. A correction or a storno
 * among them is the sharper case: a credit note already took the VAT back in
 * the ledger, and there is no fiscal document behind it.
 *
 * (c) MISMATCH — `issued` documents whose invoicer-reported total disagrees
 * with what ventPay itself asked for. ventPay's own figure is the source of
 * truth; this is what catches the day the two stop agreeing.
 *
 * One tenant's failure does not stop the others, exactly like
 * `ventpay:reconcile` beside it — a broken query for one tenant must not
 * leave every other tenant's fiscal health unchecked for the night.
 */
final class VentpayCheckFiscalCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:check-fiscal
        {--tenant= : One tenant id, instead of every tenant.}';

    /** @var string */
    protected $description = 'Alarm on stuck fiscal documents and on a mismatch with the invoicer.';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $stuckAfterHours = (int) Config::get('ventpay.invoicing.stuck_after_hours', 24);

        $failed = 0;
        $problem = false;

        /** @var array<string, true> $stuckIds */
        $stuckIds = [];
        /** @var array<string, true> $creditDrivenIds */
        $creditDrivenIds = [];
        /** @var list<string> $mismatchLines */
        $mismatchLines = [];

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            try {
                /**
                 * @var list<StuckFiscalDocument> $stuck
                 * @var list<MismatchedFiscalDocument> $mismatched
                 */
                [$stuck, $mismatched, $unreported] = $context->runFor(
                    $tenant->id,
                    function () use ($stuckAfterHours): array {
                        $health = app(FiscalHealth::class);

                        return [$health->stuck($stuckAfterHours), $health->mismatched(), $health->unreportedCount()];
                    },
                );
            } catch (Throwable $e) {
                // Carried on, exactly like `ventpay:reconcile`: one tenant's
                // broken query must not leave every other tenant's fiscal
                // health unchecked for the night.
                $failed++;

                Log::error('A fiscal health check failed for one tenant.', [
                    'tenant_id' => $tenant->id,
                    'reason' => SafeReason::of($e),
                ]);

                continue;
            }

            foreach ($stuck as $document) {
                $stuckIds[$document->id] = true;

                if ($document->isCreditDriven()) {
                    $creditDrivenIds[$document->id] = true;
                }
            }

            foreach ($mismatched as $document) {
                // No buyer data and no provider message here — the two
                // figures and the ids that let a person find the row, and
                // nothing this table does not already keep for eight years.
                //
                // NET ALONGSIDE GROSS: a gross that still adds up says nothing
                // about the split behind it, and the apportioned VAT drifting
                // by a minor unit while the gross holds is exactly the shape
                // #62 (c) exists to catch — invisible if the alarm only ever
                // named the gross.
                $mismatchLines[] = sprintf(
                    'fiscal_document=%s billing_document=%s credit=%s kind=%s expected_gross=%d reported_gross=%d expected_net=%s reported_net=%s %s',
                    $document->id,
                    $document->billingDocumentId,
                    $document->billingDocumentCreditId ?? '-',
                    $document->kind->value,
                    $document->expectedGrossMinor,
                    $document->reportedGrossMinor,
                    $document->expectedNetMinor === null ? '-' : (string) $document->expectedNetMinor,
                    $document->reportedNetMinor === null ? '-' : (string) $document->reportedNetMinor,
                    $document->currency,
                );
            }

            if ($stuck !== [] || $mismatched !== []) {
                $this->warn(sprintf(
                    '%s: %d stuck, %d mismatched.',
                    $tenant->slug,
                    count($stuck),
                    count($mismatched),
                ));
            }

            if ($unreported > 0) {
                // Informational, not a failure: nothing was heard to compare
                // against, which is a different statement from disagreeing.
                $this->info(sprintf('%s: %d unreported (informational).', $tenant->slug, $unreported));
            }
        }

        if ($stuckIds !== []) {
            $problem = true;

            Log::error('Fiscal documents are stuck and need a person (HUMAN-QUEUE #62 (a)).', [
                'ids' => array_keys($stuckIds),
                // Called out separately: a stuck correction or storno is a
                // credit note that already took the VAT back in the ledger,
                // with no fiscal document behind it — the sharper of the two
                // shapes this alarm exists for.
                'credit_driven_ids' => array_keys($creditDrivenIds),
            ]);
        }

        if ($mismatchLines !== []) {
            $problem = true;

            Log::error('Fiscal documents disagree with the invoicer about what was issued (HUMAN-QUEUE #62 (c)).', [
                'documents' => $mismatchLines,
            ]);
        }

        if ($failed > 0) {
            // A non-zero exit, so the scheduler's own alerting sees it — a
            // check that silently did not run is indistinguishable from one
            // that found nothing.
            $this->error("{$failed} tenant check(s) failed; see the log.");

            return self::FAILURE;
        }

        if ($problem) {
            $this->error('Stuck or mismatched fiscal documents were found; see the log.');

            return self::FAILURE;
        }

        $this->info('No stuck or mismatched fiscal documents.');

        return self::SUCCESS;
    }
}
