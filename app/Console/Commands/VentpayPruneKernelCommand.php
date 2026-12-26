<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes the kernel's expired working data.
 *
 * idempotency_keys hold a stored response body, outbox_events hold a payload,
 * the billing run's own log is keyed by subscription_id, a change note is
 * whatever somebody typed about a customer, and `reasons` (HUMAN-QUEUE #72,
 * #95 c) is whatever an administrator typed about a dunning override, a
 * gateway account stop/resume, or an invoicer activation: all of them will
 * contain or point at customer data, so all of them need a retention period
 * and a way to end it. The note is cleared rather than deleted — its event is
 * the record and stays; a `reasons` row has no event of its own to leave
 * standing, so it is deleted outright. Without one, "we keep it forever" is
 * the policy by default, which is not a policy anyone chose — and a
 * retention rule in a config file with nothing that acts on it is the same
 * policy wearing a better hat.
 *
 * It runs on the owner connection deliberately. Giving the application role
 * DELETE on these tables to enable a prune would also give it DELETE on the
 * request path, and an audit-adjacent record that the request path can remove
 * is not a record.
 *
 * And it scopes itself per tenant, which is not belt and braces. Every one of
 * these tables has FORCE ROW LEVEL SECURITY, so the policy applies to the
 * owner as well — without the session variable set the predicate compares
 * against NULL and nothing matches. In development the owner happens to be a
 * superuser and the policy is skipped, so the command appears to work; on a
 * deployment where it is not, the same command would report "Deleted 0" and
 * succeed, for ever. A retention rule that silently deletes nothing is the
 * worst of the three possible outcomes, because it looks like the good one.
 */
final class VentpayPruneKernelCommand extends Command
{
    /**
     * What an aged-out explanation is replaced with.
     *
     * Not null: the item's CHECK constraint ties `explained` to having an
     * explanation, and nulling it would either break the row or force the
     * state back to open — reopening a month years after it closed. The
     * sentence goes; the fact that somebody accounted for it stays.
     */
    private const REDACTED = '[retention]';

    /** @var string */
    protected $signature = 'ventpay:prune-kernel
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description =
        'Delete expired idempotency keys, delivered outbox events and old billing run logs, '
        .'and clear expired change notes';

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $connection = $database->connection($connectionName);

        $dryRun = (bool) $this->option('dry-run');

        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $tenants = $connection->table('tenants')->orderBy('id')->pluck('id');

        $keysBefore = Date::now()->subHours((int) Config::get('ventpay.retention.idempotency_grace_hours'));
        $eventsBefore = Date::now()->subDays((int) Config::get('ventpay.retention.outbox_days'));
        $runsBefore = Date::now()->subDays((int) Config::get('ventpay.retention.billing_run_log_days'));
        $dunningBefore = Date::now()->subMonths((int) Config::get('ventpay.retention.dunning_months'));
        $snapshotsBefore = Date::now()->subMonths((int) Config::get('ventpay.retention.entitlement_snapshot_months'));
        $notesBefore = Date::now()->subDays((int) Config::get('ventpay.retention.change_note_days'));
        $explanationsBefore = Date::now()
            ->subDays((int) Config::get('ventpay.retention.reconciliation_explanation_days'));
        $deliveriesBefore = Date::now()->subDays((int) Config::get('ventpay.retention.webhook_log_days'));
        $apiLogBefore = Date::now()->subDays((int) Config::get('ventpay.retention.api_request_log_days'));
        $usageBefore = Date::now()->subDays((int) Config::get('ventpay.retention.usage_days'));
        $reasonsBefore = Date::now()->subDays((int) Config::get('ventpay.retention.reason_days'));
        $stepUpsBefore = Date::now()->subDays((int) Config::get('ventpay.retention.step_up_days', 90));
        $viesDays = (int) Config::get('ventpay.retention.unused_vies_check_days');
        $viesBefore = Date::now()->subDays($viesDays);
        // A queued or failed export never gets an expiry of its own, so its
        // age is measured from creation, against the same window a finished
        // file lives for.
        $exportsStuckBefore = Date::now()->subHours((int) Config::get('ventpay.lists.export.file_hours', 24));
        $reportsStuckBefore = Date::now()->subHours((int) Config::get('ventpay.reports.file_hours', 24));

        // A check the VIES cache may still serve must not be pruned from under
        // it: the determination citing it would then fail on its foreign key
        // (or this prune on the delete). Refused loudly, not guessed around.
        $pruneChecks = $viesDays > (int) Config::get('ventpay.tax.vies_cache_days');

        if (! $pruneChecks) {
            $this->components->warn('unused_vies_check_days is not longer than vies_cache_days; unused VIES checks are not pruned.');
        }

        $deletedKeys = 0;
        $deletedEvents = 0;
        $deletedRuns = 0;
        $deletedDunning = 0;
        $deletedSnapshots = 0;
        $deletedDeliveries = 0;
        $deletedChecks = 0;
        $deletedApiLines = 0;
        $deletedReasons = 0;
        $deletedExports = 0;
        $deletedStepUps = 0;
        $clearedUsage = 0;
        $clearedNotes = 0;
        $clearedExplanations = 0;
        $wouldDelete = 0;
        $wouldClear = 0;

        foreach ($tenants as $tenantId) {
            // The policy reads this, and the owner is not exempt from it.
            $connection->statement('select set_config(?, ?, false)', [$variable, (string) $tenantId]);

            $keys = $connection->table('idempotency_keys')->where('expires_at', '<', $keysBefore);
            // Delivered events only: an unpublished or dead-lettered event is
            // unfinished business, and pruning it would lose it.
            $events = $connection->table('outbox_events')
                ->whereNotNull('published_at')
                ->where('published_at', '<', $eventsBefore);

            // Finished runs only, and the items go with them through the
            // cascade. A run still in flight is not old, however long ago it
            // started. Defensive rather than measured: a run that started a
            // year ago and never finished is a bug somewhere else, and this
            // is here so the prune is not the thing that hides it.
            $runs = $connection->table('billing_runs')
                ->whereNotNull('finished_at')
                ->where('finished_at', '<', $runsBefore);

            // Finished deliveries. The row carries the event's payload — a
            // customer id, amounts, document ids — and, on failure, a snippet
            // of somebody else's response, so it has the same reason to end
            // that the outbox events do. Only finished ones: a delivery still
            // climbing the ladder is unfinished business, and a dead-lettered
            // one is a question nobody has answered yet.
            $deliveries = $connection->table('webhook_deliveries')
                ->where('status', 'delivered')
                ->where('delivered_at', '<', $deliveriesBefore);

            // Billed usage, long after the invoice it is behind — CLEARED,
            // not deleted. The personal data is the reporter's own batch name,
            // not the row: reporters put usernames and addresses in such
            // fields. The row itself is the evidence behind a line on a fiscal
            // document that keeps its own years, and deleting it would mean
            // nobody could say afterwards what a charge was made of. The same
            // rule the change notes already follow: the record stays, the part
            // with an end date goes.
            $apiLines = $connection->table('api_request_logs')
                ->where('created_at', '<', $apiLogBefore);

            $usageReferences = $connection->table('usage_records')
                ->whereNotNull('billed_on_document_id')
                ->where('recorded_at', '<', $usageBefore)
                ->where('reference', 'not like', self::REDACTED.'%');

            // Finished chases and their attempts. The cascade carries the
            // attempts, which the application role deliberately cannot delete
            // — this command runs as the owner, which is the only way an
            // append-only table can ever have an end.
            $dunning = $connection->table('dunning_processes')
                ->whereNotNull('ended_at')
                ->where('ended_at', '<', $dunningBefore);

            // A SUBQUERY, not a PHP id array read out beforehand: the set of
            // ids this matches is evaluated by Postgres itself, against
            // `dunning_processes` AS IT STANDS at the moment this query runs
            // — which only matters, and only works, because this is now
            // DELETED BEFORE `$dunning` below, in the same transaction. A
            // plucked array read at this point in the method would still be
            // correct today, but would silently go stale the moment anything
            // reordered the two deletes without noticing the dependency.
            //
            // "Deleted together with the process" (HUMAN-QUEUE #72, #95 c
            // follow-up) is a stronger promise than `reason_days` alone can
            // keep: a reason is written the moment an admin overrides, which
            // can be long before the process ENDS, and `dunning_months`
            // counts from `ended_at` in CALENDAR months while `reason_days`
            // counts from the reason's own `created_at` in a fixed number of
            // days — two clocks that are not guaranteed to agree to the day.
            // Deleting the dunning reasons keyed to the SAME selection the
            // process delete uses removes the question entirely rather than
            // trusting the two windows to stay in order.
            //
            // Excludes what the age-based `$reasons` query below already
            // counts, so a reason old enough to qualify BOTH ways is not
            // counted twice in the dry-run total.
            // The tenant named explicitly here too, on both the outer query
            // and the subquery — the same defence `$checks` (`vies_checks`)
            // below already applies: an owner that bypasses row level
            // security would otherwise match a dunning process id against
            // every tenant's `reasons`, not only this one's.
            $dunningReasons = $connection->table('reasons')
                ->where('tenant_id', (string) $tenantId)
                ->where('subject_type', 'dunning_process')
                ->whereIn('subject_id', fn (Builder $query) => $query->select('id')->from('dunning_processes')
                    ->where('tenant_id', (string) $tenantId)
                    ->whereNotNull('ended_at')
                    ->where('ended_at', '<', $dunningBefore))
                ->where('created_at', '>=', $reasonsBefore);

            // Entitlement history past its window. The rows say who a customer
            // was and that they stopped paying — personal data with an end,
            // and the table is append-only for the application, so the owner
            // connection is the only way it ever has one.
            //
            // The newest row per customer is kept whatever its age — but only
            // while it still grants something. A `revoked` newest row is not
            // "the entitlement in force", it is the absence of one, and
            // keeping a customer's plan and limits for ever to record that
            // they have nothing is exactly the personal data this window
            // exists to end.
            $snapshots = $connection->table('entitlement_snapshots')
                ->where('created_at', '<', $snapshotsBefore)
                ->where(fn (Builder $outer) => $outer
                    ->whereExists(fn (Builder $query) => $query
                        ->from('entitlement_snapshots as newer')
                        ->whereColumn('newer.customer_id', 'entitlement_snapshots.customer_id')
                        ->whereColumn('newer.tenant_id', 'entitlement_snapshots.tenant_id')
                        ->whereColumn('newer.version', '>', 'entitlement_snapshots.version'))
                    ->orWhere('access', 'revoked'));

            // A reason past its own window (HUMAN-QUEUE #72, #95 c): DELETED,
            // not cleared — unlike the rows above, a `reasons` row has
            // nothing else worth keeping once its text is gone. The audit
            // entry that holds this row's id as `reason_ref` stays exactly as
            // it is; `Reasons::find()` answers null for it from here on, and
            // the screen that reads it shows "reason deleted". The tenant
            // named explicitly, the same defence `$checks` below applies.
            $reasons = $connection->table('reasons')
                ->where('tenant_id', (string) $tenantId)
                ->where('created_at', '<', $reasonsBefore);

            // The note, not the event. `subscription_events` is append-only
            // by grant and carries the coded reason, which is the trail; the
            // note is what a person wrote in their own words, and it is the
            // part a deletion request is about. Clearing it leaves the history
            // standing, which is the whole reason the two are separate
            // columns rather than one careful habit.
            // A check no determination cites is a cache entry, not tax
            // evidence (HUMAN-QUEUE #47); for a sole trader the number is a
            // person. A cited one stays for the document's eight years.
            // The tenant in the query as well: an owner that bypasses row
            // level security would otherwise judge one tenant's check by
            // another tenant's determinations.
            $checks = $connection->table('vies_checks')
                ->where('tenant_id', (string) $tenantId)
                ->where('requested_at', '<', $viesBefore)
                ->whereNotExists(fn (Builder $query) => $query
                    ->from('tax_determinations')
                    ->whereColumn('tax_determinations.vies_check_id', 'vies_checks.id'));

            $notes = $connection->table('subscription_events')
                ->whereNotNull('note')
                ->where('created_at', '<', $notesBefore);

            // The same shape again: the finding is the record and stays, the
            // words somebody wrote about a named customer's payment are the
            // part with an end date. The item keeps its state — an explained
            // difference does not become open again because the sentence
            // explaining it aged out, or the month would reopen itself years
            // later.
            $explanations = $connection->table('reconciliation_items')
                ->whereNotNull('explanation')
                ->where('explained_at', '<', $explanationsBefore);

            // The async list exports (UI v2 U5): a finished file past its
            // expiry (names and e-mail addresses, on the local disk until
            // ventVault), and a queued or failed row past the window — its
            // `params` hold the filters somebody typed, free text included.
            // Without this the only sweep was the next export job of the same
            // tenant, so a tenant that stopped exporting kept its last file.
            // Step-up challenges (ADR 0005): the fact is in the audit; the row,
            // with the person's subject on it, ends here.
            $stepUps = $connection->table('step_up_challenges')->where('tenant_id', (string) $tenantId)->where('created_at', '<', $stepUpsBefore);

            $exports = $connection->table('admin_exports')
                ->where('tenant_id', (string) $tenantId)
                ->where(fn (Builder $query) => $query
                    ->where('expires_at', '<', Date::now())
                    ->orWhere(fn (Builder $stuck) => $stuck
                        ->whereNull('expires_at')
                        ->whereIn('status', ['queued', 'failed'])
                        ->where('created_at', '<', $exportsStuckBefore)));

            // The accounting report files (M7.10): the same sweep, the same
            // rule — a finished file past its expiry, a stuck request, and the
            // row only once the file is gone.
            $reportExports = $connection->table('report_exports')
                ->where('tenant_id', (string) $tenantId)
                ->where(fn (Builder $query) => $query
                    ->where('expires_at', '<', Date::now())
                    ->orWhere(fn (Builder $stuck) => $stuck
                        ->whereNull('expires_at')
                        ->whereIn('status', ['queued', 'failed'])
                        ->where('created_at', '<', $reportsStuckBefore)));

            if ($dryRun) {
                $wouldDelete += $exports->count() + $reportExports->count();
            } else {
                $deletedExports += $this->sweepExports($connection, $exports->get(['id', 'path']), (string) $tenantId);
                $deletedExports += $this->sweepExports($connection, $reportExports->get(['id', 'path']), (string) $tenantId, 'report_exports');
            }

            if ($dryRun) {
                $wouldDelete += $keys->count() + $events->count() + $runs->count()
                    + $dunning->count() + $snapshots->count() + $deliveries->count() + ($pruneChecks ? $checks->count() : 0)
                    + $reasons->count() + $dunningReasons->count() + $apiLines->count() + $stepUps->count();
                $wouldClear += $usageReferences->count();
                $wouldClear += $notes->count() + $explanations->count();

                continue;
            }

            // One transaction per tenant: a prune that fails halfway through
            // (a constraint this command did not anticipate, a connection
            // drop) must not leave one tenant with some of its expired rows
            // gone and the rest still standing — the next run has to find
            // the SAME tenant in the SAME "fully due" state it started in,
            // not a mix the counts above no longer describe.
            $connection->transaction(function () use (
                $connection, $dunning, $dunningReasons, $snapshots, $keys, $events, $runs, $deliveries,
                $pruneChecks, $checks, $reasons, $usageReferences, $notes, $explanations, $apiLines, $stepUps,
                &$deletedStepUps, &$deletedDunning, &$deletedReasons, &$deletedSnapshots, &$deletedKeys, &$deletedEvents,
                &$deletedRuns, &$deletedDeliveries, &$deletedChecks, &$clearedUsage, &$clearedNotes,
                &$clearedExplanations, &$deletedApiLines,
            ): void {
                // BEFORE `$dunning`, not after — see the long comment on
                // `$dunningReasons` above for why the order itself is load-
                // bearing, not incidental.
                $deletedReasons += $dunningReasons->delete();
                $deletedDunning += $dunning->delete();
                $deletedSnapshots += $snapshots->delete();
                $deletedKeys += $keys->delete();
                $deletedEvents += $events->delete();
                $deletedRuns += $runs->delete();
                $deletedDeliveries += $deliveries->delete();
                $deletedChecks += $pruneChecks ? $checks->delete() : 0;
                $deletedApiLines += $apiLines->delete();
                $deletedStepUps += $stepUps->delete();
                $deletedReasons += $reasons->delete();
                // The reference becomes its own id, so the row stays unique
                // and stops carrying somebody else's string.
                $clearedUsage += $usageReferences->update([
                    'reference' => $connection->raw("'".self::REDACTED."-' || id::text"),
                ]);
                // Cleared, not deleted: the event is the record, the note is
                // the part with an end date.
                $clearedNotes += $notes->update(['note' => null]);
                $clearedExplanations += $explanations->update([
                    'explanation' => self::REDACTED,
                    'explained_by' => self::REDACTED,
                ]);
            });
        }

        // Whatever happens, leave the connection unscoped: a pooled owner
        // connection carrying the last tenant's id into the next command is a
        // cross-tenant read waiting to happen.
        $connection->statement('select set_config(?, ?, false)', [$variable, '']);

        // ventPay's own 3DS links (#25/#90 a): not tenant-scoped, so outside
        // the loop. A day past expiry — long enough for the 410 — an expired
        // link is an encrypted capability with no reader, and it goes.
        $expiredLinks = $connection->table('payment_action_links')->where('expires_at', '<', Date::now()->subDay());

        if ($dryRun) {
            $wouldDelete += $expiredLinks->count();
        } else {
            $deletedKeys += $expiredLinks->delete();
        }

        if ($dryRun) {
            // Two different things, two numbers: a deleted row is gone, a
            // cleared note leaves its event standing.
            $this->components->info(
                "{$wouldDelete} expired row(s) would be deleted and {$wouldClear} change note(s) cleared."
            );

            return self::SUCCESS;
        }

        $this->components->info(
            "Deleted {$deletedKeys} idempotency key(s), {$deletedEvents} delivered outbox event(s), "
            ."{$deletedDeliveries} delivered webhook(s), {$deletedChecks} unused VIES check(s), "
            ."{$deletedRuns} finished billing run(s), {$deletedApiLines} developer-log line(s), {$deletedDunning} finished dunning process(es), "
            ."{$deletedSnapshots} superseded entitlement snapshot(s), {$deletedExports} expired list export(s), {$deletedStepUps} step-up challenge(s) and {$deletedReasons} expired reason(s); "
            ."cleared {$clearedNotes} change note(s) and {$clearedUsage} usage reference(s). "
            ."Redacted {$clearedExplanations} reconciliation explanation(s). "
            .'Across '.count($tenants).' tenant(s).'
        );

        return self::SUCCESS;
    }

    /**
     * The file first, then the row — and the row only once the file is gone.
     * A row without its file is harmless; a file without its row is personal
     * data nobody will ever look for again. A file that is already missing
     * counts as gone (a failed job deletes its own), and a disk error leaves
     * the row for the next run rather than stopping the others.
     *
     * @param  iterable<object>  $expired
     */
    private function sweepExports(ConnectionInterface $connection, iterable $expired, string $tenantId, string $table = 'admin_exports'): int
    {
        $disk = Storage::disk('local');
        $deleted = 0;

        foreach ($expired as $export) {
            // A failed run may have left a half-written file with no path
            // recorded; the job writes to one place only.
            $path = is_string($export->path) && $export->path !== '' ? $export->path : "exports/{$tenantId}/{$export->id}.csv";

            // A report file without a recorded path was never finished: the job
            // deletes its own partial file, so there is none to look for.
            if ($table === 'report_exports' && ! (is_string($export->path) && $export->path !== '')) {
                $path = "reports/{$tenantId}/none/{$export->id}";
            }

            try {
                $disk->delete($path);

                if ($disk->exists($path)) {
                    continue;
                }
            } catch (Throwable $e) {
                // The class, never the message: a message can carry a path.
                $this->components->warn('An expired export file could not be deleted: '.$e::class);

                continue;
            }

            $deleted += $connection->table($table)
                ->where('tenant_id', $tenantId)
                ->where('id', $export->id)
                ->delete();
        }

        return $deleted;
    }
}
