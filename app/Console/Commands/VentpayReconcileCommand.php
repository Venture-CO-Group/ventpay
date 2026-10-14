<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Support\Logging\SafeReason;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * The daily run of specifikáció 14.5.
 *
 * Every tenant, every currency it has actually moved money in, for one day.
 * Daily rather than monthly because a difference found on the second of the
 * month is a question somebody can still answer from memory, and one found on
 * the thirtieth is an archaeology project.
 *
 * One tenant's failure does not stop the others. A provider outage during the
 * night would otherwise mean no tenant gets reconciled, and the first anybody
 * hears of it is a month that will not close.
 */
final class VentpayReconcileCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:reconcile
        {--date= : The day to reconcile, YYYY-MM-DD. Defaults to yesterday.}
        {--from= : Start of an explicit window, ISO 8601. Use with --until.}
        {--until= : End of an explicit window, exclusive. Use with --from.}
        {--tenant= : One tenant id, instead of every tenant.}
        {--mode= : test or live (default: every world this deployment serves)}';

    /** @var string */
    protected $description = 'Compare the provider\'s books with ours for one day.';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        try {
            [$from, $until] = $this->window();
        } catch (InvalidArgumentException $e) {
            // A command answers a bad option with a message and an exit code,
            // not a stack trace: the operator running this at four in the
            // morning is reading a scheduler's mail, not a debugger.
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // ONCE, before any tenant work. Whether the configured provider can
        // report its own ledger is a property of the PROVIDER — identical for
        // every tenant, and knowable without touching one. Asked inside the
        // loop instead, the first tenant in an arbitrary order collects a
        // `failed` reconciliation run row for a condition that is not its
        // doing and not its problem, every night, for ever: the same false
        // finger-pointing the per-tenant tolerance was written to avoid, moved
        // from the log into the database.
        $unreportable = $this->providerCannotReport();

        if ($unreportable !== null) {
            $this->error($unreportable);

            return self::FAILURE;
        }

        $only = $this->option('tenant');
        $failed = 0;
        /** @var array<string, true> $unattributed */
        $unattributed = [];
        /** @var array<string, true> $unreadable */
        $unreadable = [];

        foreach ($tenants->all() as $tenant) {
            foreach ($this->modesToSweep() as $mode) {
                if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                    continue;
                }

                // Only the currencies this tenant has actually moved money in.
                // Every registered currency means a full paged walk of the
                // provider's ledger per tenant per currency, every night, for
                // balances that do not exist.
                foreach ($this->currenciesFor($context, $tenant->id, $mode) as $currency) {
                    try {
                        $outcome = $context->runFor(
                            $tenant->id,
                            fn () => app(Reconciliation::class)->run($from, $until, $currency), $mode
                        );
                    } catch (UnsupportedCapability $e) {
                        // The belt to the check above's braces, for the case the
                        // check above cannot see: a per-tenant adapter whose
                        // capabilities depend on the tenant's own provider account.
                        // Still not carried on — one identical failure per tenant
                        // per currency buries the one fact that matters.
                        $this->error($this->cannotReport($e));

                        return self::FAILURE;
                    } catch (Throwable $e) {
                        // Logged and carried on. One tenant's provider outage must
                        // not leave every other tenant unreconciled — and an
                        // exception that stops the loop is exactly how that
                        // happens, silently, for as long as the outage lasts.
                        $failed++;

                        Log::error('A reconciliation run failed.', [
                            'tenant_id' => $tenant->id,
                            'currency' => $currency->code,
                            'reason' => SafeReason::of($e),
                        ]);

                        continue;
                    }

                    foreach ($outcome->diagnostics->unattributed as $reference) {
                        $unattributed[$reference] = true;
                    }

                    foreach ($outcome->diagnostics->unreadable as $reference) {
                        $unreadable[$reference] = true;
                    }

                    if ($outcome->result->findings === []) {
                        continue;
                    }

                    $this->warn(sprintf(
                        '%s %s: %d difference(s).',
                        $this->inMode($tenant->slug, $mode),
                        $currency->code,
                        count($outcome->result->findings),
                    ));
                }
            }
        }

        if ($unattributed !== []) {
            // Once, at the end, and deduplicated. The provider's ledger is the
            // whole platform's, so every tenant's run sees the same
            // unclaimed movements — said per tenant it is two hundred
            // identical lines a night, which is how the most alarming thing
            // this job can report becomes the thing nobody reads.
            //
            // A movement no tenant claims is a charge nobody created, or one
            // whose ownership row was lost. Neither belongs in a tenant's
            // findings, and neither may be dropped.
            Log::error('The provider reported movements no tenant claims.', [
                'window' => $from->toIso8601String().'/'.$until->toIso8601String(),
                'references' => array_keys($unattributed),
            ]);
        }

        if ($unreadable !== []) {
            // A movement the adapter could not parse. Not fatal — one row in a
            // new shape must not stop every tenant's reconciliation — but the
            // operator sees exactly which row, and the provider's answer for
            // it is unaccounted for until somebody teaches the adapter.
            Log::error('The provider reported movements this adapter could not read.', [
                'window' => $from->toIso8601String().'/'.$until->toIso8601String(),
                'references' => array_keys($unreadable),
            ]);
        }

        if ($failed > 0) {
            // A non-zero exit, so the scheduler's own alerting sees it. A
            // reconciliation that silently did not run is indistinguishable
            // from one that found nothing.
            $this->error("{$failed} reconciliation run(s) failed; see the log.");

            return self::FAILURE;
        }

        $this->info('Reconciliation finished for '.$from->toIso8601String().'/'.$until->toIso8601String().'.');

        return self::SUCCESS;
    }

    /**
     * The reason this run cannot happen at all, or null.
     *
     * Resolved outside any tenant: `capabilities()` is a statement about the
     * adapter, not about whoever is asking. A provider that cannot be resolved
     * at all is NOT this check's business — that is a configuration error the
     * per-tenant path reports with its own words.
     */
    private function providerCannotReport(): ?string
    {
        try {
            $gateway = app(PaymentGateway::class);
            $gateway->capabilities()->require('payout_reporting');
        } catch (UnsupportedCapability $e) {
            return $this->cannotReport($e);
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function cannotReport(UnsupportedCapability $e): string
    {
        return 'The configured payment provider cannot report its own ledger, so there is '
            .'nothing to reconcile against. This is not an outage and not a tenant '
            .'problem: the adapter says so itself. ('.$e->getMessage().')';
    }

    /**
     * The currencies this tenant has settled anything in.
     *
     * Through Payments' own read model, not a query against its table: the
     * answer is a fact about its rows, and a console command reading them
     * directly is the module boundary crossed where no import check would see
     * it. Every registered currency instead would mean a full paged walk of
     * the provider's ledger per tenant per currency, every night, for balances
     * that do not exist.
     *
     * @return list<Currency>
     */
    private function currenciesFor(TenantContext $context, string $tenantId, Mode $mode): array
    {
        $used = $context->runFor($tenantId, fn (): array => app(SettledMovements::class)->currenciesUsed(), $mode);

        if ($used !== []) {
            return $used;
        }

        // A tenant that has settled nothing still needs a run, because the
        // close asks whether every day of the month was looked at — and a
        // tenant with no payments would otherwise never be able to close a
        // month at all, for ever. One empty run over the ledger currency says
        // "we looked, there was nothing", which is a different statement from
        // silence.
        return [app(Currencies::class)->get((string) Config::get('ventpay.money.ledger_currency'))];
    }

    /**
     * The window to reconcile.
     *
     * A day by default, and an explicit pair when a day is too much. That pair
     * is not a convenience: the ledger fetch refuses a window holding more
     * movements than it will hold in memory, and it tells the operator to use
     * a shorter one — which was an instruction nobody could follow while this
     * command took only whole days. An error that asks for a step that does
     * not exist is worse than no error, because the month it blocks cannot be
     * closed any other way.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function window(): array
    {
        $from = $this->option('from');
        $until = $this->option('until');

        if (is_string($from) && $from !== '' && is_string($until) && $until !== '') {
            $start = Carbon::parse($from, 'UTC');
            $end = Carbon::parse($until, 'UTC');

            if ($start >= $end) {
                throw new InvalidArgumentException('--from must be before --until.');
            }

            if ($end->isFuture()) {
                // A window reaching into the future compares a period half of
                // which has not happened. The close guards against counting
                // such a run as coverage; refusing it here means nobody has to
                // discover that from a month that will not close.
                throw new InvalidArgumentException('--until must be in the past; there is nothing to compare yet.');
            }

            return [$start, $end];
        }

        if (is_string($from) || is_string($until)) {
            throw new InvalidArgumentException('--from and --until are given together or not at all.');
        }

        $day = $this->day();
        $start = $day->copy()->startOfDay();
        $end = $start->copy()->addDay();

        if ($end->isFuture()) {
            // The same rule as for an explicit window, and for the same
            // reason: a day that has not ended has nothing to compare. The
            // close already refuses to count such a run as coverage, so this
            // only stops a meaningless row — but two options validated
            // differently is how one of them quietly becomes the way round the
            // other.
            throw new InvalidArgumentException('--date must be a day that has ended.');
        }

        return [$start, $end];
    }

    private function day(): Carbon
    {
        $given = $this->option('date');

        if (is_string($given) && $given !== '') {
            return Carbon::parse($given, 'UTC');
        }

        // Yesterday, not today: the provider's own books for a day are not
        // settled until the day is over, and reconciling a day still in
        // progress reports every payment made since midnight as missing.
        return Carbon::now('UTC')->subDay();
    }
}
