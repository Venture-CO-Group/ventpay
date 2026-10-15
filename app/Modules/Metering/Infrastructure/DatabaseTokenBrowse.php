<?php

declare(strict_types=1);

namespace App\Modules\Metering\Infrastructure;

use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Metering\Domain\TokenLot;
use App\Modules\Metering\Domain\TokenTransaction;
use App\Modules\Metering\Domain\TokenTransactionKind;
use App\Modules\Metering\Domain\TokenTransactionPage;
use App\Modules\Metering\Domain\TokenWallet;
use App\Modules\Metering\Domain\TokenWalletPage;
use App\Modules\Platform\Domain\Listing\ListFilter;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use App\Modules\Platform\Domain\Paging\SequenceCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Token wallets for the admin screens, under row level security — an unbound
 * connection sees nothing.
 */
final readonly class DatabaseTokenBrowse implements TokenBrowse
{
    public function __construct(private DatabaseManager $database) {}

    public function page(?string $cursor = null, int $limit = 25, ListFilter $filter = new ListFilter): TokenWalletPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->table('token_wallets')->orderBy('created_at')->orderBy('id')->limit($limit + 1);

        // UI v2 U5: the filter bar's narrowing, every part a bound parameter.
        if (($from = $filter->fromBoundary()) !== null) {
            $query->where('created_at', '>=', $from);
        }

        if (($to = $filter->toExclusiveBoundary()) !== null) {
            $query->where('created_at', '<', $to);
        }

        if ($filter->lowBalance) {
            // The wallet's own `isLow()`, in SQL: a threshold is set and the balance is at or under it.
            $query->whereNotNull('low_balance_threshold')->whereColumn('balance', '<=', 'low_balance_threshold');
        }

        if (($like = $filter->likePattern()) !== null) {
            $query->whereRaw("product_key ilike ? escape '\\'", [$like]);
        }

        $after = KeysetCursor::decode($cursor);

        if ($after !== null) {
            $query->whereRaw('(created_at, id) > (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new TokenWalletPage(
            wallets: array_map(fn (object $row): TokenWallet => TokenWalletRows::wallet($row), $rows),
            nextCursor: $hasMore && $last !== null && $last->created_at !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function detail(string $walletId): ?TokenWallet
    {
        if (! Str::isUuid($walletId)) {
            return null;
        }

        $row = $this->table('token_wallets')->where('id', $walletId)->first();

        return $row === null ? null : TokenWalletRows::wallet($row);
    }

    public function transactions(string $walletId, ?string $cursor = null, int $limit = 25): TokenTransactionPage
    {
        if (! Str::isUuid($walletId)) {
            return new TokenTransactionPage([]);
        }

        $limit = max(1, min($limit, 100));

        // Named columns: the caller's reference and consumption key never
        // leave the database for this read. By `sequence`, the order they
        // were written in — `created_at` ties inside one request.
        $query = $this->table('token_transactions')
            ->select(['kind', 'amount', 'expires_at', 'created_at', 'sequence'])
            ->where('wallet_id', $walletId)
            ->orderByDesc('sequence')
            ->limit($limit + 1);

        $before = SequenceCursor::decode($cursor);

        if ($before !== null) {
            $query->where('sequence', '<', $before->sequence);
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new TokenTransactionPage(
            transactions: array_map(fn (object $row): TokenTransaction => new TokenTransaction(
                kind: TokenTransactionKind::from((string) $row->kind),
                amount: (int) $row->amount,
                expiresAt: $row->expires_at === null ? null : Carbon::parse((string) $row->expires_at),
                createdAt: Carbon::parse((string) $row->created_at),
            ), $rows),
            nextCursor: $hasMore && $last !== null ? SequenceCursor::at((int) $last->sequence)->encode() : null,
        );
    }

    public function openLots(string $walletId): array
    {
        if (! Str::isUuid($walletId)) {
            return [];
        }

        // A CORRELATED sum per lot, as the write side does — it reaches the
        // `(tenant_id, lot_id)` index. The first version joined a subquery
        // grouping every allocation of the tenant, read on every detail view.
        $remaining = 't.amount - coalesce((select sum(a.amount) from token_allocations a where a.lot_id = t.id), 0)';

        return $this->table('token_transactions as t')
            ->select(['t.amount', 't.expires_at', 't.created_at'])
            ->selectRaw("{$remaining} as remaining")
            ->where('t.wallet_id', $walletId)
            ->where('t.kind', TokenTransactionKind::Purchase->value)
            ->whereRaw("{$remaining} > 0")
            // The same order `DatabaseTokenWallets::openLots()` consumes in,
            // so the screen lists the lots in the order they will be used.
            ->orderBy('t.sequence')->get()
            ->map(fn (object $row): TokenLot => new TokenLot(
                purchased: (int) $row->amount,
                remaining: (int) $row->remaining,
                expiresAt: $row->expires_at === null ? null : Carbon::parse((string) $row->expires_at),
                purchasedAt: Carbon::parse((string) $row->created_at),
                expired: $row->expires_at !== null && Carbon::parse((string) $row->expires_at)->lte(now()),
            ))->values()->all();
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
