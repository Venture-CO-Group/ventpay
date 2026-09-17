<?php

declare(strict_types=1);

namespace App\Modules\Metering\Infrastructure;

use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Metering\Domain\TokenMovement;
use App\Modules\Metering\Domain\TokenWallet;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Tokens, written down (specifikáció 16).
 *
 * Every movement goes through one transaction that does three things together:
 * writes the append-only row, allocates it against the lots it came from, and
 * moves the materialised balance. Apart, any two of them could disagree — and a
 * balance that disagrees with its own movements is discovered by a customer
 * counting, not by us.
 *
 * The consumption key is enforced by a unique index rather than a check. The
 * report arrives from somewhere else — a signature service, a webhook, a job —
 * and everything out there retries. Two concurrent reports of the same
 * envelope both see "no row yet"; only the index can decide between them
 * without holding a lock across the whole wallet.
 */
final readonly class DatabaseTokenWallets implements TokenWallets
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Outbox $outbox,
    ) {}

    public function open(string $customerId, string $productKey): TokenWallet
    {
        $existing = $this->wallets()
            ->where('customer_id', $customerId)
            ->where('product_key', $productKey)
            ->first();

        if ($existing !== null) {
            return $this->hydrate($existing);
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            $this->wallets()->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'customer_id' => $customerId,
                'product_key' => $productKey,
                'balance' => 0,
                'overdraft_limit' => 0,
                'low_balance_threshold' => Config::get('ventpay.tokens.low_balance_threshold'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two first uses at once. The index decided which one opened it.
            return $this->hydrate((object) $this->wallets()
                ->where('customer_id', $customerId)
                ->where('product_key', $productKey)
                ->first());
        }

        return $this->hydrate((object) $this->wallets()->where('id', $id)->first());
    }

    public function find(string $walletId): TokenWallet
    {
        $row = $this->wallets()->where('id', $walletId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No token wallet {$walletId} in this tenant.");
        }

        return $this->hydrate($row);
    }

    public function balance(string $walletId): int
    {
        return $this->find($walletId)->balance;
    }

    public function purchase(
        string $walletId,
        int $tokens,
        string $reference,
        ?Carbon $expiresAt = null,
    ): TokenMovement {
        if ($tokens <= 0) {
            throw new InvalidArgumentException('A token purchase adds tokens; the quantity must be positive.');
        }

        return $this->database->connection()->transaction(function () use ($walletId, $tokens, $reference, $expiresAt): TokenMovement {
            $wallet = $this->lock($walletId);

            $movement = $this->write($walletId, $tokens, 'purchase', null, $reference, $expiresAt);

            $this->moveBalance($walletId, (int) $wallet->balance + $tokens);

            $this->outbox->record(new OutboxEvent('token_package.purchased', [
                'wallet_id' => $walletId,
                'customer_id' => (string) $wallet->customer_id,
                'tokens' => $tokens,
                'reference' => $reference,
            ]));

            // Buying puts the wallet back above the line, so the next crossing
            // is worth announcing again. Without this a customer who tops up
            // never hears about running low a second time.
            $this->wallets()->where('id', $walletId)->update(['low_balance_announced' => false]);

            return $movement;
        });
    }

    public function consume(string $walletId, int $tokens, string $consumptionKey): TokenMovement
    {
        if ($tokens <= 0) {
            throw new InvalidArgumentException('A consumption spends tokens; the quantity must be positive.');
        }

        if (trim($consumptionKey) === '') {
            // Without a key there is no idempotency, and the specification
            // calls that the module's most important rule. A caller that has
            // nothing to name the use by has not decided what it is charging
            // for.
            throw new InvalidArgumentException('A consumption needs a key that names what was paid for.');
        }

        $existing = $this->transactions()->where('consumption_key', $consumptionKey)->first();

        if ($existing !== null) {
            return $this->movementFrom($existing);
        }

        return $this->database->connection()->transaction(function () use ($walletId, $tokens, $consumptionKey): TokenMovement {
            $wallet = $this->lock($walletId);

            $available = (int) $wallet->balance + (int) $wallet->overdraft_limit;

            if ($tokens > $available) {
                // Refused whole. A partial consumption would charge for a
                // service that did not happen, and leave the caller with no
                // way to tell how much of it did.
                throw new InsufficientTokens($tokens, $available);
            }

            try {
                $movement = $this->write($walletId, -$tokens, 'consumption', $consumptionKey);
            } catch (UniqueConstraintViolationException) {
                // The same report arrived twice at once. The index decided;
                // this one reads back what the winner wrote rather than
                // charging a second time.
                return $this->movementFrom((object) $this->transactions()
                    ->where('consumption_key', $consumptionKey)
                    ->first());
            }

            $this->allocate($movement->id, $walletId, $tokens);

            $balance = (int) $wallet->balance - $tokens;
            $this->moveBalance($walletId, $balance);

            $this->outbox->record(new OutboxEvent('tokens.consumed', [
                'wallet_id' => $walletId,
                'customer_id' => (string) $wallet->customer_id,
                'tokens' => $tokens,
                'consumption_key' => $consumptionKey,
            ]));

            $this->announceLowBalance($walletId, $wallet, $balance);

            return $movement;
        });
    }

    public function expire(Carbon $asOf): int
    {
        $expired = 0;

        foreach ($this->expiredLots($asOf) as $lot) {
            $remaining = (int) $lot->remaining;

            if ($remaining <= 0) {
                // Spent before it could expire. Nothing to write off — and
                // writing one anyway would take tokens the customer already
                // used, a second time.
                continue;
            }

            $expired += $this->database->connection()->transaction(
                function () use ($lot): int {
                    $wallet = $this->lock((string) $lot->wallet_id);

                    // Re-read under the lock: a consumption may have taken the
                    // rest of this lot between the scan and here, and expiring
                    // it then would push the balance below what the customer
                    // actually has.
                    $left = $this->remainingOn((string) $lot->id);

                    if ($left <= 0) {
                        return 0;
                    }

                    $movement = $this->write((string) $lot->wallet_id, -$left, 'expiry');

                    $this->allocations()->insert([
                        'id' => (string) Str::uuid(),
                        'tenant_id' => $this->tenants->id(),
                        'transaction_id' => $movement->id,
                        'lot_id' => (string) $lot->id,
                        'amount' => $left,
                        'created_at' => Date::now(),
                        'updated_at' => Date::now(),
                    ]);

                    $this->moveBalance((string) $lot->wallet_id, (int) $wallet->balance - $left);

                    $this->outbox->record(new OutboxEvent('tokens.expired', [
                        'wallet_id' => (string) $lot->wallet_id,
                        'customer_id' => (string) $wallet->customer_id,
                        'tokens' => $left,
                        'lot_id' => (string) $lot->id,
                    ]));

                    return $left;
                }
            );
        }

        return $expired;
    }

    /**
     * Lots past their day that still have tokens on them, oldest first.
     *
     * @return list<object{id: string, wallet_id: string, remaining: int|string}>
     */
    private function expiredLots(Carbon $asOf): array
    {
        /** @var list<object{id: string, wallet_id: string, remaining: int|string}> $lots */
        $lots = $this->transactions()
            ->where('kind', 'purchase')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $asOf)
            ->selectRaw(
                'token_transactions.id,
                 token_transactions.wallet_id,
                 token_transactions.amount - coalesce((
                    select sum(a.amount) from token_allocations a where a.lot_id = token_transactions.id
                 ), 0) as remaining'
            )
            ->orderBy('token_transactions.expires_at')
            ->orderBy('token_transactions.sequence')
            ->get()
            ->all();

        return $lots;
    }

    private function remainingOn(string $lotId): int
    {
        $lot = $this->transactions()
            ->where('id', $lotId)
            ->selectRaw(
                'amount - coalesce((
                    select sum(a.amount) from token_allocations a where a.lot_id = token_transactions.id
                 ), 0) as remaining'
            )
            ->first();

        return (int) ($lot->remaining ?? 0);
    }

    public function allowOverdraft(string $walletId, int $limit): void
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('An overdraft limit is a depth, not a direction.');
        }

        $this->wallets()->where('id', $walletId)->update([
            'overdraft_limit' => $limit,
            'updated_at' => Date::now(),
        ]);
    }

    /**
     * Take the tokens from the oldest lots first (specifikáció 16.2).
     *
     * Recorded rather than inferred. "The oldest tokens expire" is only true
     * if something knows which lot each consumption came from — otherwise the
     * expiry job is guessing from two totals, and a customer who bought twice
     * loses the wrong ones.
     */
    private function allocate(string $transactionId, string $walletId, int $tokens): void
    {
        $remaining = $tokens;
        $now = Date::now();

        foreach ($this->openLots($walletId) as $lot) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, (int) $lot->remaining);

            $this->allocations()->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'transaction_id' => $transactionId,
                'lot_id' => (string) $lot->id,
                'amount' => $take,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $remaining -= $take;
        }

        // What is left is overdraft: spent against tokens nobody has bought
        // yet. It has no lot, and saying so by writing nothing is better than
        // inventing one — the next purchase does not retroactively become the
        // source of a consumption that preceded it.
    }

    /**
     * Lots with tokens still on them, oldest first.
     *
     * @return list<object{id: string, remaining: int|string}>
     */
    private function openLots(string $walletId): array
    {
        /** @var list<object{id: string, remaining: int|string}> $lots */
        $lots = $this->transactions()
            ->where('wallet_id', $walletId)
            ->where('kind', 'purchase')
            ->selectRaw(
                'token_transactions.id,
                 token_transactions.amount - coalesce((
                    select sum(a.amount) from token_allocations a where a.lot_id = token_transactions.id
                 ), 0) as remaining'
            )
            // By the order they were written in. `created_at` cannot answer
            // this: two purchases in the same second — or under a frozen
            // clock, or in one request — carry the same timestamp, and FIFO
            // would fall back to whichever uuid happens to sort first.
            ->orderBy('token_transactions.sequence')
            ->get()
            ->filter(fn (object $lot): bool => (int) $lot->remaining > 0)
            ->values()
            ->all();

        return $lots;
    }

    private function announceLowBalance(string $walletId, object $wallet, int $balance): void
    {
        $threshold = $wallet->low_balance_threshold;

        if ($threshold === null || $balance > (int) $threshold) {
            return;
        }

        if ((bool) $wallet->low_balance_announced) {
            // Once per crossing (specifikáció 16.3). Announced on every
            // consumption below the line, the warning becomes the normal state
            // of the account and stops being read.
            return;
        }

        $this->wallets()->where('id', $walletId)->update(['low_balance_announced' => true]);

        $this->outbox->record(new OutboxEvent('token.balance_low', [
            'wallet_id' => $walletId,
            'customer_id' => (string) $wallet->customer_id,
            'balance' => $balance,
            'threshold' => (int) $threshold,
        ]));
    }

    private function write(
        string $walletId,
        int $amount,
        string $kind,
        ?string $consumptionKey = null,
        ?string $reference = null,
        ?Carbon $expiresAt = null,
    ): TokenMovement {
        $id = (string) Str::uuid();
        $now = Date::now();

        $this->transactions()->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'wallet_id' => $walletId,
            'amount' => $amount,
            'kind' => $kind,
            'consumption_key' => $consumptionKey,
            'expires_at' => $expiresAt,
            'reference' => $reference,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return new TokenMovement($id, $walletId, $amount, $kind, $consumptionKey);
    }

    private function moveBalance(string $walletId, int $balance): void
    {
        $this->wallets()->where('id', $walletId)->update([
            'balance' => $balance,
            'updated_at' => Date::now(),
        ]);
    }

    private function lock(string $walletId): object
    {
        $row = $this->wallets()->where('id', $walletId)->lockForUpdate()->first();

        if ($row === null) {
            throw new InvalidArgumentException("No token wallet {$walletId} in this tenant.");
        }

        return $row;
    }

    private function movementFrom(object $row): TokenMovement
    {
        return new TokenMovement(
            (string) $row->id,
            (string) $row->wallet_id,
            (int) $row->amount,
            (string) $row->kind,
            $row->consumption_key === null ? null : (string) $row->consumption_key,
        );
    }

    private function hydrate(object $row): TokenWallet
    {
        return new TokenWallet(
            id: (string) $row->id,
            customerId: (string) $row->customer_id,
            productKey: (string) $row->product_key,
            balance: (int) $row->balance,
            overdraftLimit: (int) $row->overdraft_limit,
            lowBalanceThreshold: $row->low_balance_threshold === null ? null : (int) $row->low_balance_threshold,
        );
    }

    private function wallets(): Builder
    {
        return $this->database->connection()->table('token_wallets');
    }

    private function transactions(): Builder
    {
        return $this->database->connection()->table('token_transactions');
    }

    private function allocations(): Builder
    {
        return $this->database->connection()->table('token_allocations');
    }
}
