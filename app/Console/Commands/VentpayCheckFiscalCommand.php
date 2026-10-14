<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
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
 * with what ventPay itself asked for, OR whose answer carried a total this
 * adapter could not even read. ventPay's own figure is the source of truth;
 * this is what catches the day the two stop agreeing, or the day the answer
 * stops being something this adapter can parse at all.
 *
 * One tenant's failure does not stop the others, exactly like
 * `ventpay:reconcile` beside it — a broken query for one tenant must not
 * leave every other tenant's fiscal health unchecked for the night. And
 * within one tenant, one of the three checks throwing does not hide the
 * other two's findings: each runs and is logged independently, because a
 * `mismatched()` bug must not bury every tenant's `stuck()` ids for as long
 * as it takes to fix.
 */
final class VentpayCheckFiscalCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:check-fiscal
        {--tenant= : One tenant id, instead of every tenant.}
        {--mode= : test or live (default: every world this deployment serves)}';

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
            foreach ($this->modesToSweep() as $mode) {
                if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                    continue;
                }

                try {
                    $result = $context->runFor($tenant->id, fn (): array => $this->checkOneTenant($tenant->id, $stuckAfterHours), $mode);
                } catch (Throwable $e) {
                    // The BINDING itself failing is a different event from any of
                    // the four reads inside `checkOneTenant()` failing — it means
                    // this tenant was never even reached, so none of the four
                    // `try`/`catch` blocks in there ran at all. Caught HERE rather
                    // than left to escape: an uncaught exception would stop the
                    // loop outright, and every tenant after this one would go
                    // unchecked for the night — precisely the failure the four
                    // inner `try`/`catch` blocks exist to prevent one level down.
                    $failed++;
                    $this->logCheckFailure($tenant->id, 'bind', $e);

                    continue;
                }

                if ($result['failed']) {
                    $failed++;
                }

                foreach ($result['stuck'] as $document) {
                    $stuckIds[$document->id] = true;

                    if ($document->isCreditDriven()) {
                        $creditDrivenIds[$document->id] = true;
                    }
                }

                foreach ($result['mismatched'] as $document) {
                    $mismatchLines[] = $this->mismatchLine($document);
                }

                if ($result['stuck'] !== [] || $result['mismatched'] !== []) {
                    $this->warn(sprintf(
                        '%s: %d stuck, %d mismatched.',
                        $this->inMode($tenant->slug, $mode),
                        count($result['stuck']),
                        count($result['mismatched']),
                    ));
                }

                if ($result['unreported'] > 0 || $result['noExpectedAmounts'] > 0) {
                    // Informational, not a failure — but a SCHEDULED run has to
                    // leave a trace of what it saw whether or not it alarmed, or
                    // an operator reading only the alarms has no way to tell a
                    // quiet night from a run that quietly stopped noticing
                    // anything at all. `$this->info()` alone does not survive
                    // past the console's own output.
                    Log::warning('Fiscal documents with nothing to compare (informational).', [
                        'tenant_id' => $tenant->id,
                        'unreported' => $result['unreported'],
                        'no_expected_amounts' => $result['noExpectedAmounts'],
                    ]);

                    $this->info(sprintf(
                        '%s: %d unreported, %d with no expected amount (informational).',
                        $this->inMode($tenant->slug, $mode),
                        $result['unreported'],
                        $result['noExpectedAmounts'],
                    ));
                }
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

    /**
     * The three reads for one tenant, EACH IN ITS OWN `try`/`catch` — a bug in
     * `mismatched()` must not swallow `stuck()`'s ids for the same tenant, and
     * the reverse. One failing check still marks the tenant failed, and the
     * command still exits non-zero; it just does not cost the other two
     * checks their findings to say so.
     *
     * @return array{
     *     stuck: list<StuckFiscalDocument>,
     *     mismatched: list<MismatchedFiscalDocument>,
     *     unreported: int,
     *     noExpectedAmounts: int,
     *     failed: bool,
     * }
     */
    private function checkOneTenant(string $tenantId, int $stuckAfterHours): array
    {
        $health = app(FiscalHealth::class);

        $stuck = [];
        $mismatched = [];
        $unreported = 0;
        $noExpectedAmounts = 0;
        $failed = false;

        try {
            $stuck = $health->stuck($stuckAfterHours);
        } catch (Throwable $e) {
            $failed = true;
            $this->logCheckFailure($tenantId, 'stuck', $e);
        }

        try {
            $mismatched = $health->mismatched();
        } catch (Throwable $e) {
            $failed = true;
            $this->logCheckFailure($tenantId, 'mismatched', $e);
        }

        try {
            $unreported = $health->unreportedCount();
        } catch (Throwable $e) {
            $failed = true;
            $this->logCheckFailure($tenantId, 'unreported', $e);
        }

        try {
            $noExpectedAmounts = $health->noExpectedAmountsCount();
        } catch (Throwable $e) {
            $failed = true;
            $this->logCheckFailure($tenantId, 'no_expected_amounts', $e);
        }

        return [
            'stuck' => $stuck,
            'mismatched' => $mismatched,
            'unreported' => $unreported,
            'noExpectedAmounts' => $noExpectedAmounts,
            'failed' => $failed,
        ];
    }

    private function logCheckFailure(string $tenantId, string $check, Throwable $e): void
    {
        // Carried on, exactly like `ventpay:reconcile`: one tenant's broken
        // query must not leave every other tenant's fiscal health unchecked
        // for the night — and now, one CHECK'S broken query must not hide the
        // other checks' findings for the same tenant either.
        Log::error('A fiscal health check failed for one tenant.', [
            'tenant_id' => $tenantId,
            'check' => $check,
            'reason' => SafeReason::of($e),
        ]);
    }

    /**
     * No buyer data and no provider message here — the two figures and the
     * ids that let a person find the row, and nothing this table does not
     * already keep for eight years.
     *
     * NET ALONGSIDE GROSS: a gross that still adds up says nothing about the
     * split behind it, and the apportioned VAT drifting by a minor unit while
     * the gross holds is exactly the shape #62 (c) exists to catch — invisible
     * if the alarm only ever named the gross.
     */
    private function mismatchLine(MismatchedFiscalDocument $document): string
    {
        return sprintf(
            'fiscal_document=%s billing_document=%s credit=%s kind=%s expected_gross=%s reported_gross=%s expected_net=%s reported_net=%s currency=%s%s',
            $document->id,
            $document->billingDocumentId,
            $document->billingDocumentCreditId ?? '-',
            $document->kind->value,
            $document->expectedGrossMinor === null ? '-' : (string) $document->expectedGrossMinor,
            $document->reportedGrossMinor === null ? '-' : (string) $document->reportedGrossMinor,
            $document->expectedNetMinor === null ? '-' : (string) $document->expectedNetMinor,
            $document->reportedNetMinor === null ? '-' : (string) $document->reportedNetMinor,
            $document->currency,
            // Named explicitly rather than left to be inferred from a missing
            // figure: a null `reported_gross` could otherwise read as "the
            // invoicer reported nothing", which is a different, non-alarming
            // fact from "it reported something this adapter could not read".
            $document->reportedUnreadable ? ' reported_unreadable=true' : '',
        );
    }
}
