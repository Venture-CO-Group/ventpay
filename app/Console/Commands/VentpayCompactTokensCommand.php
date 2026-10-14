<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Metering\Domain\ReferenceDigest;
use App\Modules\Metering\Infrastructure\DatabaseTokenWallets;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Compacts old token movements (M6.6d — HUMAN-QUEUE #54).
 *
 * The movements are the truth behind a balance, and they carried the
 * consuming app's references and keys for ever. Compaction removes only what
 * nets to zero:
 *
 * - purchases (lots) older than the detail window that are EXHAUSTED — their
 *   allocations add up to what was bought;
 * - consumptions and expiries older than the window that are FULLY
 *   ALLOCATED — every token they took is accounted for by a lot;
 *
 * and of those, only the closed set: a lot goes only if everything that drew
 * from it goes, a draw only if every lot it drew from goes. Such a set sums to
 * zero by construction, so the wallet's balance does not move; an `opening`
 * row records that the history before it was folded, and the balance is
 * checked against the remaining movements before anything commits.
 *
 * The risks #54 names are handled where they live: the wallet row is locked
 * for the whole of it (a consumption takes the same lock), the selection is
 * idempotent (a second run finds nothing to fold), and every removed
 * consumption key becomes a keyed tombstone that a retry of it runs into.
 */
final class VentpayCompactTokensCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:compact-tokens
        {--dry-run : Report what would be folded and change nothing}
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Fold old token movements that net to zero into an opening row, keeping every balance.';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
        private readonly ReferenceDigest $digests,
    ) {
        parent::__construct();
    }

    public function handle(DatabaseManager $database): int
    {
        if (Config::get('ventpay.retention.token_compaction_enabled') !== true) {
            // Off until the detail window is approved (#54, decision 2). The
            // liability release is booked per allocation since M6.4b PR 5, and
            // paid lots are never folded; what remains open is how long the
            // detail behind a released token must be kept.
            $this->info('Token compaction is off (ventpay.retention.token_compaction_enabled); nothing was folded.');

            return self::SUCCESS;
        }

        $days = (int) Config::get('ventpay.retention.token_detail_days');

        if ($days < 365) {
            // A year at the least: the dispute this history answers — "you
            // charged me four times for the same signature" — arrives with an
            // annual statement.
            $this->error("ventpay.retention.token_detail_days is {$days}; token detail is kept for at least a year.");

            return self::FAILURE;
        }

        $connectionName = (string) $this->option('connection');

        if ($connectionName === '' || $connectionName === (string) Config::get('database.default')) {
            $this->error('--connection must be the owner connection: the movements are append-only for the application role.');

            return self::FAILURE;
        }

        $owner = $database->connection($connectionName);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $modeVariable = (string) Config::get('ventpay.tenancy.mode_variable');
        $cutoff = Date::now()->subDays($days);
        $dryRun = (bool) $this->option('dry-run');
        $folded = 0;
        $wallets = 0;
        $failed = 0;

        try {
            foreach ($owner->table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
                $tenantId = (string) $tenantId;
                $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

                foreach ($owner->table('token_wallets')->where('tenant_id', $tenantId)->orderBy('id')->pluck('livemode', 'id') as $walletId => $livemode) {
                    // Each wallet in its own failure boundary: one that does
                    // not add up must not stop every wallet after it, every
                    // month, in the same order.
                    try {
                        // The wallet's own world, for the rows the fold
                        // writes: the owner reads both, and the column
                        // default takes the mode from the session (ADR 0004).
                        $owner->statement('select set_config(?, ?, false)', [$modeVariable, $livemode === true ? 'true' : 'false']);

                        $count = $this->compactWallet($owner, $connectionName, $tenantId, (string) $walletId, $cutoff, $dryRun);
                    } catch (Throwable $e) {
                        $failed++;
                        Log::error('ventPay could not compact a token wallet.', [
                            'tenant_id' => $tenantId,
                            'wallet_id' => (string) $walletId,
                            'exception' => $e::class,
                        ]);

                        continue;
                    }

                    if ($count > 0) {
                        $folded += $count;
                        $wallets++;
                    }
                }
            }
        } finally {
            $owner->statement('select set_config(?, ?, false), set_config(?, ?, false)', [$variable, '', $modeVariable, '']);
        }

        $verb = $dryRun ? 'would be folded' : 'folded';
        $this->info("{$folded} token movement(s) {$verb} across {$wallets} wallet(s), older than {$cutoff->toDateString()}.");

        if ($failed > 0) {
            $this->warn("{$failed} wallet(s) could not be compacted; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function compactWallet(
        ConnectionInterface $owner,
        string $connectionName,
        string $tenantId,
        string $walletId,
        Carbon $cutoff,
        bool $dryRun,
    ): int {
        return (int) $owner->transaction(function () use ($owner, $connectionName, $tenantId, $walletId, $cutoff, $dryRun): int {
            // The wallet's own lock — the one every consumption, purchase and
            // expiry takes — for the whole selection and the fold.
            $wallet = $owner->table('token_wallets')->where('tenant_id', $tenantId)->where('id', $walletId)->lockForUpdate()->first();

            if ($wallet === null) {
                return 0;
            }

            $old = $owner->table('token_transactions')
                ->where('tenant_id', $tenantId)
                ->where('wallet_id', $walletId)
                ->where('created_at', '<', $cutoff)
                ->whereIn('kind', ['purchase', 'consumption', 'expiry'])
                // A PAID lot stays (M6.4b): its row is what makes a replayed
                // payment credit nothing again (the unique billing document
                // on it), and the trail from the invoice to the revenue it
                // released. A draw from it then stays too — the closed set
                // below narrows to what it can fold without it.
                ->whereNull('billing_document_id')
                ->get(['id', 'kind', 'amount', 'consumption_key'])
                ->keyBy('id');

            if ($old->isEmpty()) {
                return 0;
            }

            // By a subquery, not an id list: a busy wallet's first run has tens
            // of thousands of old rows, and a bound list of them passes the
            // 65 535-parameter limit.
            $oldIds = fn ($query) => $query->select('id')->from('token_transactions')
                ->where('tenant_id', $tenantId)->where('wallet_id', $walletId)->where('created_at', '<', $cutoff);

            $allocations = $owner->table('token_allocations')
                ->where('tenant_id', $tenantId)
                ->where(fn ($query) => $query->whereIn('transaction_id', $oldIds)->orWhereIn('lot_id', $oldIds))
                ->get(['transaction_id', 'lot_id', 'amount']);

            $removable = $this->closedSet($old, $allocations);

            if ($removable === []) {
                return 0;
            }

            if ($dryRun) {
                return count($removable);
            }

            $sum = 0;

            foreach ($removable as $id) {
                $sum += (int) $old[$id]->amount;
            }

            if ($sum !== 0) {
                // Not by construction, then: a lot and its draws disagree.
                // Nothing is folded on a set that would move the balance.
                throw new RuntimeException("Wallet {$walletId}: the movements to fold sum to {$sum}, not zero; nothing was folded.");
            }

            $now = Date::now();
            $keyId = $this->digests->currentKeyId();

            foreach ($removable as $id) {
                $key = $old[$id]->consumption_key;

                if ($key !== null) {
                    $owner->table('token_compacted_keys')->insertOrIgnore([
                        'id' => (string) Str::uuid(),
                        'tenant_id' => $tenantId,
                        'wallet_id' => $walletId,
                        'key_id' => $keyId,
                        'key_digest' => $this->digests->of($tenantId, DatabaseTokenWallets::COMPACTED_KEY_SCOPE, (string) $key),
                        'created_at' => $now,
                    ]);
                }
            }

            // The allocations go with their transactions (on delete cascade).
            foreach (array_chunk($removable, 1000) as $chunk) {
                $owner->table('token_transactions')->where('tenant_id', $tenantId)->whereIn('id', $chunk)->delete();
            }

            $owner->table('token_transactions')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'wallet_id' => $walletId,
                'amount' => 0,
                'kind' => 'opening',
                'reference' => 'compacted:'.count($removable),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $remaining = (int) $owner->table('token_transactions')->where('tenant_id', $tenantId)->where('wallet_id', $walletId)->sum('amount');

            if ($remaining !== (int) $wallet->balance) {
                // The invariant the whole module rests on. Checked before the
                // commit, so a fold that would change what the customer has
                // never happens at all.
                throw new RuntimeException("Wallet {$walletId}: the balance would no longer equal its movements; nothing was folded.");
            }

            $this->maintenance->record(
                connection: $connectionName,
                command: 'ventpay:compact-tokens',
                target: 'token_transactions',
                affected: count($removable),
                actor: $this->actors->actor(),
                options: ['tenant_id' => $tenantId, 'wallet_id' => $walletId],
                cutoff: $cutoff,
            );

            return count($removable);
        });
    }

    /**
     * The movements that can go together: exhausted lots and fully allocated
     * draws, narrowed until every allocation among them has both ends inside.
     *
     * @param  Collection<string, \stdClass>  $old
     * @param  Collection<int, \stdClass>  $allocations
     * @return list<string>
     */
    private function closedSet($old, $allocations): array
    {
        $allocated = [];
        $drawn = [];

        foreach ($allocations as $allocation) {
            $allocated[(string) $allocation->lot_id] = ($allocated[(string) $allocation->lot_id] ?? 0) + (int) $allocation->amount;
            $drawn[(string) $allocation->transaction_id] = ($drawn[(string) $allocation->transaction_id] ?? 0) + (int) $allocation->amount;
        }

        $candidates = [];

        foreach ($old as $id => $row) {
            $amount = (int) $row->amount;

            $whole = $row->kind === 'purchase'
                ? ($allocated[$id] ?? 0) === $amount
                : ($drawn[$id] ?? 0) === -$amount;

            if ($whole) {
                $candidates[$id] = true;
            }
        }

        // Narrow to a fixed point: an allocation with one end outside the set
        // takes the other end out too.
        do {
            $changed = false;

            foreach ($allocations as $allocation) {
                $lot = (string) $allocation->lot_id;
                $draw = (string) $allocation->transaction_id;

                if (isset($candidates[$lot]) !== isset($candidates[$draw])) {
                    unset($candidates[$lot], $candidates[$draw]);
                    $changed = true;
                }
            }
        } while ($changed);

        return array_keys($candidates);
    }
}
