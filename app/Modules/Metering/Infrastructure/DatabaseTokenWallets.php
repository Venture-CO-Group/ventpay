<?php

declare(strict_types=1);

namespace App\Modules\Metering\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Metering\Domain\ConsumptionKeyReused;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Metering\Domain\PaidWalletOverdraftRefused;
use App\Modules\Metering\Domain\ReferenceDigest;
use App\Modules\Metering\Domain\RevokedTokens;
use App\Modules\Metering\Domain\TokenMovement;
use App\Modules\Metering\Domain\TokenWallet;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Allocator;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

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
    /** What a revocation's movement key starts with; no consumption may. */
    public const REVOCATION_PREFIX = 'revoke:';

    /**
     * Fixed forever. A release's event id is derived from its allocation's id
     * — random, but written once with the row — so the outbox row, and the
     * ledger entry booked from it, carry one id per release for good.
     */
    private const RELEASE_NAMESPACE = '0193fb44-8e2a-7c61-b5d9-1f3a7c9e4d28';

    /**
     * The scope the tombstones of compacted consumption keys are signed
     * under — distinct from any meter's, so a usage reference and a token key
     * that happen to be the same string never collide.
     */
    public const COMPACTED_KEY_SCOPE = 'token-consumption-key';

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Outbox $outbox,
        private AuditLog $audit,
        private CurrentActor $actors,
        private ReferenceDigest $digests,
        private Currencies $currencies,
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
            // On a savepoint, for the same reason as the consumption insert: a
            // failed statement aborts the whole PostgreSQL transaction, so
            // without it the read-back below dies with SQLSTATE 25P02 and this
            // recovery path is dead code in exactly the race it is written for.
            // `open()` runs inside a caller's transaction often enough — a
            // billing run, a provisioning step — for that to be the normal
            // case, not the exotic one.
            $this->database->connection()->transaction(fn () => $this->wallets()->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'customer_id' => $customerId,
                'product_key' => $productKey,
                'balance' => 0,
                'overdraft_limit' => 0,
                'low_balance_threshold' => Config::get('ventpay.tokens.low_balance_threshold'),
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        } catch (UniqueConstraintViolationException) {
            // Two first uses at once. The index decided which one opened it.
            $winner = $this->wallets()
                ->where('customer_id', $customerId)
                ->where('product_key', $productKey)
                ->first();

            if ($winner === null) {
                // The index said the row exists and the read says it does not.
                // Casting `null` to an object here would have produced a wallet
                // with an empty id, and the next write would have gone nowhere.
                throw new RuntimeException("The token wallet for {$customerId}/{$productKey} lost the race to a row that is not there.");
            }

            return $this->hydrate($winner);
        }

        return $this->find($id);
    }

    public function walletFor(string $customerId, string $productKey): ?TokenWallet
    {
        $row = $this->wallets()
            ->where('customer_id', $customerId)
            ->where('product_key', $productKey)
            ->first();

        return $row === null ? null : $this->hydrate($row);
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
        return $this->purchaseLot($walletId, $tokens, $reference, $expiresAt, null, null);
    }

    public function creditPaidLot(
        string $walletId,
        int $tokens,
        string $reference,
        ?Carbon $expiresAt,
        Money $value,
        string $billingDocumentId,
    ): TokenMovement {
        if ($value->isNegative()) {
            throw new InvalidArgumentException('A paid lot cannot be worth less than nothing.');
        }

        if (! in_array($value->currency->code, TokenPackages::CURRENCIES, true)) {
            // What is released is booked at the forints the sale was booked
            // at (M6.14), and only a currency packages are sold in has one.
            throw new InvalidArgumentException("A paid token lot cannot be valued in {$value->currency->code}; token packages are not sold in it.");
        }

        return $this->purchaseLot($walletId, $tokens, $reference, $expiresAt, $value, $billingDocumentId);
    }

    public function revokeUnspent(string $billingDocumentId, string $reference): RevokedTokens
    {
        $lot = $this->transactions()->where('billing_document_id', $billingDocumentId)->first(['id', 'wallet_id', 'value_currency', 'expires_at']);

        if ($lot === null) {
            throw new InvalidArgumentException("No paid token lot for billing document {$billingDocumentId}.");
        }

        $currency = $this->currencies->get((string) $lot->value_currency);
        // The DOCUMENT is in the key, not only the caller's reference: a
        // credit-note key is unique per document, the movement key per
        // tenant, and the same reference on two orders must be two
        // revocations — not the second finding the first and taking nothing.
        //
        // The caller's reference goes in as a digest: a fixed length whatever
        // the operator typed, and their words do not travel to the consumer
        // app in the `token_wallet.debited` it is published as.
        $key = self::REVOCATION_PREFIX.$billingDocumentId.':'.substr(hash('sha256', $reference), 0, 32);

        return $this->database->connection()->transaction(function () use ($lot, $currency, $key, $reference): RevokedTokens {
            $walletId = (string) $lot->wallet_id;
            $wallet = $this->lock($walletId);

            $existing = $this->transactions()->where('consumption_key', $key)->first(['id', 'amount', 'kind', 'wallet_id']);

            if ($existing !== null) {
                // A retry — but only if it IS this lot's revocation. Anything
                // else under the key is refused rather than taken as done.
                $fromThisLot = $this->allocations()->where('transaction_id', $existing->id)->where('lot_id', $lot->id)->exists();

                if ((string) $existing->kind !== 'refund' || (string) $existing->wallet_id !== $walletId || ! $fromThisLot) {
                    throw new InvalidArgumentException('The revocation key for this lot is already used by another movement.');
                }

                return new RevokedTokens(
                    -(int) $existing->amount,
                    Money::of((int) $this->allocations()->where('transaction_id', $existing->id)->sum('value_minor'), $currency),
                );
            }

            // A lot past its day has lapsed, credit note or not: what expired
            // was revenue on its day (specifikáció 16.2), and crediting it
            // would give it back with its VAT. The lapse takes the whole
            // remainder, so nothing is left to revoke and the credit is
            // refused — which rolls this write-off back with it; the daily
            // sweep books it. Here it only guarantees an expired lot is never
            // credited.
            if ($lot->expires_at !== null && Carbon::parse((string) $lot->expires_at)->lessThanOrEqualTo(Date::now())) {
                $this->expireLot((string) $lot->id, $walletId, $wallet);
                $wallet = $this->wallets()->where('id', $walletId)->first() ?? $wallet;
            }

            $standing = $this->remainingOn((string) $lot->id);

            if ($standing <= 0) {
                return new RevokedTokens(0, Money::zero($currency));
            }

            $movement = $this->write($walletId, -$standing, 'refund', $key, $reference);
            $value = $this->allocateFromLot($movement->id, $walletId, (string) $lot->id, $standing, 'revocation');
            $balance = (int) $wallet->balance - $standing;
            $this->moveBalance($walletId, $balance);

            // Told to the consumer app like any debit: an app that keeps the
            // balance from webhooks would otherwise never hear it fell.
            $this->outbox->record(new OutboxEvent('token_wallet.debited', [
                'wallet_id' => $walletId,
                'customer_id' => (string) $wallet->customer_id,
                'tokens' => $standing,
                'consumption_key' => $key,
            ]));
            $this->announceLowBalance($walletId, $wallet, $balance);

            $this->audit->record(
                action: 'token_wallet.revoked',
                resourceType: 'token_wallet',
                resourceId: $walletId,
                actor: $this->actors->actor(),
                // `quantity`: the audit redaction would hide a `tokens` field.
                changes: ['quantity' => $standing, 'lot_id' => (string) $lot->id, 'value_minor' => $value, 'reference' => $reference],
            );

            return new RevokedTokens($standing, Money::of((int) $value, $currency));
        });
    }

    public function creditedFor(string $billingDocumentId): bool
    {
        return $this->transactions()->where('billing_document_id', $billingDocumentId)->exists();
    }

    private function purchaseLot(
        string $walletId,
        int $tokens,
        string $reference,
        ?Carbon $expiresAt,
        ?Money $value,
        ?string $billingDocumentId,
    ): TokenMovement {
        if ($tokens <= 0) {
            throw new InvalidArgumentException('A token purchase adds tokens; the quantity must be positive.');
        }

        // A lot that is already past its day is bought and lost the same night:
        // the expiry run writes the whole thing off and the event says it
        // expired, which is true and useless. Refused here and not only at the
        // endpoint, because the billing flow will buy lots too.
        if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo(Date::now())) {
            throw new InvalidArgumentException('A token lot cannot expire before it is bought.');
        }

        return $this->database->connection()->transaction(function () use ($walletId, $tokens, $reference, $expiresAt, $value, $billingDocumentId): TokenMovement {
            $wallet = $this->lock($walletId);

            if ($billingDocumentId !== null) {
                // Under the wallet's lock: a replayed payment finds the lot it
                // already paid for, and credits nothing again.
                $existing = $this->transactions()->where('billing_document_id', $billingDocumentId)->first();

                if ($existing !== null) {
                    if ((string) $existing->wallet_id !== $walletId
                        || (int) $existing->amount !== $tokens
                        || (int) $existing->value_minor !== $value?->amountMinor) {
                        throw new InvalidArgumentException("Billing document {$billingDocumentId} already credited another lot.");
                    }

                    return $this->movementFrom($existing);
                }
            }

            $movement = $this->write($walletId, $tokens, 'purchase', null, $reference, $expiresAt, $value, $billingDocumentId);

            // What was spent on overdraft has no lot behind it — it was spent
            // before anything was bought. This purchase is what pays it off,
            // and saying so here is what stops the new lot looking untouched:
            // otherwise expiry writes off tokens the customer already used,
            // pushing the balance below what they actually have and booking
            // the same tokens as revenue twice.
            $this->settleOverdraft($walletId, $movement->id, $tokens);

            $this->audit->record(
                action: 'token_wallet.credited',
                resourceType: 'token_wallet',
                resourceId: $walletId,
                actor: $this->actors->actor(),
                // `quantity`, not `tokens`. The audit redaction matches field
                // names by SUBSTRING — `token` is on its forbidden list, for
                // good reasons that have nothing to do with this module — so a
                // field called `tokens` is written as `[redacted]`. The trail
                // would then say that a wallet was credited for an unknown
                // amount: the one number the row exists to carry, gone. And
                // `audit_logs` is append-only with no DELETE grant, so it is
                // not something a later fix can repair.
                changes: ['quantity' => $tokens, 'reference' => $reference]
                    + ($billingDocumentId === null ? [] : [
                        'value_minor' => $value?->amountMinor,
                        'billing_document_id' => $billingDocumentId,
                    ]),
            );

            // A WALLET event, not the ledger's `token_package.purchased`.
            // That one books a liability and needs money; this module counts
            // tokens and has no idea what they cost. Emitting it from here
            // would either stop at the mapper for want of a currency — which
            // it did, silently, until a review ran the events through it — or
            // book a number nobody priced.
            $this->outbox->record(new OutboxEvent('token_wallet.credited', [
                'wallet_id' => $walletId,
                'customer_id' => (string) $wallet->customer_id,
                'tokens' => $tokens,
                'reference' => $reference,
            ]));

            // Only when the purchase actually clears the line. Resetting on
            // every purchase would make a series of one-token top-ups raise
            // the alarm again and again — exactly the noise the flag exists to
            // prevent.
            $threshold = $wallet->low_balance_threshold;
            $cleared = $threshold === null || ((int) $wallet->balance + $tokens) > (int) $threshold;

            $this->wallets()->where('id', $walletId)->update([
                'balance' => (int) $wallet->balance + $tokens,
                'low_balance_announced' => $cleared ? false : (bool) $wallet->low_balance_announced,
                'updated_at' => Date::now(),
            ]);

            // HUMAN-QUEUE #82 (a), both ways: a wallet that is SOLD to takes
            // no NEW overdraft. A limit set before its first paid lot shrinks
            // to what is still owed on it (zero once covered), audited — the
            // debt already run up stays settleable, no more is added.
            if ($billingDocumentId !== null) {
                $this->closeOverdraftOnPaidWallet($walletId);
            }

            return $movement;
        });
    }

    /**
     * Expired lots of this wallet lapse first, in the same transaction, and a
     * refusal is thrown only AFTER it commits, so the lapse stands. A caller
     * that wraps this in a transaction of its own and lets InsufficientTokens
     * roll that back rolls the lapse back with it — the tokens stay
     * unspendable (openLots never offers them), but wait for the sweep.
     */
    public function consume(string $walletId, int $tokens, string $consumptionKey): TokenMovement
    {
        if ($tokens <= 0) {
            throw new InvalidArgumentException('A consumption spends tokens; the quantity must be positive.');
        }

        // Trimmed, once, here. The same envelope arriving from a queue payload
        // with a trailing newline is the same envelope — and measured, the
        // untrimmed version charged five times for one signature. Case is NOT
        // folded: the key names an object in somebody else's system, and there
        // ids are case-sensitive.
        $consumptionKey = trim($consumptionKey);

        if (str_starts_with($consumptionKey, self::REVOCATION_PREFIX)) {
            // The prefix is a credit note's: a consumption under it would be
            // taken for a revocation already done, and a revocation retry
            // would be handed the consumption.
            throw new InvalidArgumentException('A consumption key may not start with "'.self::REVOCATION_PREFIX.'".');
        }

        if ($consumptionKey === '') {
            // Without a key there is no idempotency, and the specification
            // calls that the module's most important rule. A caller that has
            // nothing to name the use by has not decided what it is charging
            // for.
            throw new InvalidArgumentException('A consumption needs a key that names what was paid for.');
        }

        $existing = $this->transactions()->where('consumption_key', $consumptionKey)->first();

        if ($existing !== null) {
            return $this->sameWalletOrRefuse($existing, $walletId, $consumptionKey, $tokens);
        }

        if ($this->wasCompacted($consumptionKey)) {
            throw $this->compacted($consumptionKey);
        }

        $outcome = $this->database->connection()->transaction(function () use ($walletId, $tokens, $consumptionKey): TokenMovement|InsufficientTokens|ConsumptionKeyReused {
            $wallet = $this->lock($walletId);

            // Again under the wallet's lock: compaction takes the same lock, so
            // a key it is removing right now is either still a row (found
            // above) or already a tombstone (found here) — never neither.
            if ($this->wasCompacted($consumptionKey)) {
                return $this->compacted($consumptionKey);
            }

            // ONE reading of the clock for the whole consumption. The lapse
            // decides what expired with it, and the allocation which lots are
            // still open with it. Two readings a second apart around a lot's
            // expiry passed the cover check with the lot and then allocated
            // nothing from it: an uncovered consumption under a zero limit,
            // and the same tokens written off again later as expiry revenue.
            $now = Date::now();

            // Expired tokens lapse on their day, not on the night the sweep
            // happens to run (specifikáció 16.2). Without this a late or
            // failed sweep let a customer spend tokens that were no longer
            // theirs, and the 2300 -> 4200 move happened as a consumption
            // instead of an expiry. Under the wallet's lock, so no sweep and
            // no second consumption can interleave.
            [$wallet, $unlapsed] = $this->lapseExpiredLots($walletId, $wallet, $now, $consumptionKey);

            // A lot that could not be written off is still expired: its
            // tokens are not spendable, whatever the balance says.
            $available = (int) $wallet->balance + (int) $wallet->overdraft_limit - $unlapsed;

            if ($tokens > $available) {
                // Refused whole. A partial consumption would charge for a
                // service that did not happen, and leave the caller with no
                // way to tell how much of it did.
                //
                // RETURNED, not thrown: thrown here it would roll back the
                // lapse above, and the expired tokens would sit on the wallet
                // until the sweep — the very gap this closes.
                return new InsufficientTokens($tokens, max(0, $available));
            }

            try {
                // In a nested transaction, which PostgreSQL implements as a
                // SAVEPOINT. Without it the unique violation aborts the whole
                // transaction, and the read-back below fails with SQLSTATE
                // 25P02 — so the recovery path that exists exactly for this
                // race was dead code in exactly that race. The same lesson the
                // idempotency store and the outbox already carry.
                $movement = $this->database->connection()->transaction(
                    fn (): TokenMovement => $this->write($walletId, -$tokens, 'consumption', $consumptionKey)
                );
            } catch (UniqueConstraintViolationException) {
                // The same report arrived twice at once. The index decided;
                // this one reads back what the winner wrote rather than
                // charging a second time.
                $winner = $this->transactions()->where('consumption_key', $consumptionKey)->first();

                if ($winner === null) {
                    // Cast to an object, a missing row would have become an
                    // empty one, and the comparison below would have reported
                    // "another wallet" — a wrong answer dressed as a decision.
                    throw new RuntimeException("The consumption key {$consumptionKey} collided with a row that is not there.");
                }

                try {
                    return $this->sameWalletOrRefuse($winner, $walletId, $consumptionKey, $tokens);
                } catch (ConsumptionKeyReused $e) {
                    // Returned for the same reason as the refusal above: the
                    // lapse already written in this transaction must stand.
                    return $e;
                }
            }

            // What the lots can cover: the balance, less what sits on expired
            // lots the lapse could not write off — the rest is overdraft.
            $this->allocate($movement->id, $walletId, $tokens, $now, max(0, (int) $wallet->balance - $unlapsed));

            $balance = (int) $wallet->balance - $tokens;
            $this->moveBalance($walletId, $balance);

            $this->outbox->record(new OutboxEvent('token_wallet.debited', [
                'wallet_id' => $walletId,
                'customer_id' => (string) $wallet->customer_id,
                'tokens' => $tokens,
                'consumption_key' => $consumptionKey,
            ]));

            $this->audit->record(
                action: 'token_wallet.debited',
                resourceType: 'token_wallet',
                resourceId: $walletId,
                actor: $this->actors->actor(),
                // `quantity` for the same reason as the credit above: a field
                // named `tokens` is redacted by substring match. The key names
                // an object in the caller's system, which is what a dispute is
                // argued from: "you charged me for envelope 9f3a twice".
                changes: ['quantity' => $tokens, 'consumption_key' => $consumptionKey],
            );

            // Spendable, not raw: tokens on an expired lot that could not be
            // written off are not the customer's, and a warning computed with
            // them would stay silent while the usable balance runs out.
            $this->announceLowBalance($walletId, $wallet, $balance - $unlapsed);

            return $movement;
        });

        if ($outcome instanceof InsufficientTokens || $outcome instanceof ConsumptionKeyReused) {
            throw $outcome;
        }

        return $outcome;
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

            try {
                $expired += $this->database->connection()->transaction(
                    function () use ($lot): int {
                        $wallet = $this->lock((string) $lot->wallet_id);

                        return $this->expireLot((string) $lot->id, (string) $lot->wallet_id, $wallet);
                    }
                );
            } catch (Throwable $e) {
                // One lot's trouble is not every lot's. Without this the first
                // wallet whose limit was lowered under an overdraft — the
                // balance check then refuses — takes every later lot with it,
                // and the same lots fail again every night.
                Log::error('A token lot could not be expired.', [
                    'lot_id' => (string) $lot->id,
                    'wallet_id' => (string) $lot->wallet_id,
                    'exception' => $e::class,
                ]);
            }
        }

        return $expired;
    }

    /**
     * Writes off what is left on one lot. The caller holds the wallet's lock
     * and passes the row it read under it.
     */
    private function expireLot(string $lotId, string $walletId, object $wallet, ?string $atConsumption = null): int
    {
        // Re-read under the lock: a consumption may have taken the
        // rest of this lot between the scan and here, and expiring
        // it then would push the balance below what the customer
        // actually has.
        $left = $this->remainingOn($lotId);

        if ($left <= 0) {
            return 0;
        }

        $movement = $this->write($walletId, -$left, 'expiry');

        $this->allocateFromLot($movement->id, $walletId, $lotId, $left, 'expiry');

        $balance = (int) $wallet->balance - $left;
        $this->moveBalance($walletId, $balance);

        $this->outbox->record(new OutboxEvent('token_wallet.expired', [
            'wallet_id' => $walletId,
            'customer_id' => (string) $wallet->customer_id,
            'tokens' => $left,
            'lot_id' => $lotId,
        ]));

        // This is the only write that takes tokens from a
        // customer who got nothing in return, which makes it
        // the most likely thing anyone will ever argue about:
        // "who wrote off my five hundred tokens, and when".
        $this->audit->record(
            action: 'token_wallet.expired',
            resourceType: 'token_wallet',
            resourceId: $walletId,
            // The SYSTEM wrote it off, whichever write noticed: the sweep, or a
            // consumption whose API client happened to arrive first. The
            // consumption that triggered it is recorded beside, not as the actor
            // — "ventSign wrote off my tokens" would be false.
            actor: $atConsumption === null ? $this->actors->actor() : AuditActor::system(),
            changes: $atConsumption === null
                ? ['quantity' => $left, 'lot_id' => $lotId]
                : ['quantity' => $left, 'lot_id' => $lotId, 'trigger' => 'consumption', 'consumption_key' => $atConsumption],
        );

        // An expiry crosses the line as surely as a
        // consumption does — and it crosses it precisely when
        // the customer has stopped using the product, which is
        // when they are least likely to find out on their own.
        // Announced only here, the next consumption would carry
        // the warning, and there may not be a next consumption.
        $this->announceLowBalance($walletId, $wallet, $balance);

        return $left;
    }

    /**
     * Every lot of this wallet past its day, written off, oldest first. The
     * wallet row is read again after each write-off: the balance and the
     * low-balance flag the next one — and the consumption after — must see
     * are the ones just written.
     *
     * Each write-off in a SAVEPOINT, as the sweep isolates each lot: one that
     * the database refuses (an overdraft limit lowered under the balance) must
     * not turn a consumption into a server error. Its tokens are returned as
     * unlapsed, and the caller does not count them as spendable.
     *
     * @return array{0: object, 1: int} the fresh wallet row, and the tokens on expired lots that could not be written off
     */
    private function lapseExpiredLots(string $walletId, object $wallet, Carbon $now, string $consumptionKey): array
    {
        $unlapsed = 0;

        foreach ($this->expiredLots($now, $walletId) as $lot) {
            $remaining = (int) $lot->remaining;

            if ($remaining <= 0) {
                continue;
            }

            try {
                $written = $this->database->connection()->transaction(
                    fn (): int => $this->expireLot((string) $lot->id, $walletId, $wallet, $consumptionKey)
                );
            } catch (Throwable $e) {
                // A deadlock or serialization failure inside a savepoint does
                // not stop at the savepoint: Laravel rethrows it for the OUTER
                // transaction, which PostgreSQL has already aborted. Swallowed,
                // the next statement would die with 25P02. Let it end the
                // consumption, whole.
                if ($e instanceof DeadlockException || ($e instanceof QueryException && in_array($e->getCode(), ['40001', '40P01'], true))) {
                    throw $e;
                }

                Log::error('An expired token lot could not be written off at consumption.', [
                    'lot_id' => (string) $lot->id,
                    'wallet_id' => $walletId,
                    'exception' => $e::class,
                ]);
                $unlapsed += $remaining;

                continue;
            }

            if ($written > 0) {
                $wallet = $this->lock($walletId);
            }
        }

        return [$wallet, $unlapsed];
    }

    /**
     * Lots past their day that still have tokens on them, oldest first.
     *
     * @return list<object{id: string, wallet_id: string, remaining: int|string}>
     */
    private function expiredLots(Carbon $asOf, ?string $walletId = null): array
    {
        /** @var list<object{id: string, wallet_id: string, remaining: int|string}> $lots */
        $lots = $this->transactions()
            ->when($walletId !== null, fn (Builder $q) => $q->where('wallet_id', $walletId))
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

    /**
     * The movement this key already has — if it belongs to the same wallet.
     *
     * The key names something in the caller's world (`ventsign:envelope_9f3a`)
     * and its namespace is the tenant, not the wallet. So the same key
     * arriving for a DIFFERENT wallet is not a duplicate report, it is a
     * caller mistake — and answering it with the other wallet's movement
     * charged nobody and delivered the service for free.
     *
     * The quantity is checked for the same reason: the same key for a
     * different number of tokens is a programmer error, and swallowing it as
     * idempotency hides it for ever.
     */
    private function sameWalletOrRefuse(
        object $existing,
        string $walletId,
        string $consumptionKey,
        int $tokens,
    ): TokenMovement {
        if ((string) $existing->wallet_id !== $walletId) {
            throw new ConsumptionKeyReused($consumptionKey, 'another wallet');
        }

        if ((int) $existing->amount !== -$tokens) {
            throw new ConsumptionKeyReused($consumptionKey, 'a different quantity');
        }

        return $this->movementFrom($existing);
    }

    /**
     * How deep this wallet may go into debt.
     *
     * The most consequential switch in the module: past it a service runs for
     * free until somebody notices. So it leaves a trail, and it refuses an
     * unknown wallet rather than reporting success — an `update()` on a
     * mistyped id touches zero rows, and a `void` return would have called
     * that a win.
     */
    public function allowOverdraft(string $walletId, int $limit): void
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('An overdraft limit is a depth, not a direction.');
        }

        // Zár alatt, egy tranzakcióban az írással. Az előző érték zár nélküli
        // olvasása két egyidejű hívásnál elavult `before`-t adna, és a nyom
        // olyan átmenetet rögzítene, ami soha nem történt meg — egy audit sor,
        // ami hazudik, rosszabb annál, mintha nem is lenne.
        $this->database->connection()->transaction(function () use ($walletId, $limit): void {
            $wallet = $this->lock($walletId);

            // HUMAN-QUEUE #82 (a): a wallet that is SOLD to takes no overdraft
            // — a consumption no purchase ever covers is service without
            // revenue or VAT. Lowering to zero is always allowed.
            if ($limit > 0 && $this->transactions()->where('wallet_id', $walletId)->whereNotNull('billing_document_id')->exists()) {
                throw new PaidWalletOverdraftRefused($walletId);
            }

            $this->wallets()->where('id', $walletId)->update([
                'overdraft_limit' => $limit,
                'updated_at' => Date::now(),
            ]);

            $this->audit->recordChange(
                action: 'token_wallet.overdraft_changed',
                resourceType: 'token_wallet',
                resourceId: $walletId,
                actor: $this->actors->actor(),
                before: ['overdraft_limit' => (int) $wallet->overdraft_limit],
                after: ['overdraft_limit' => $limit],
            );
        });
    }

    private function closeOverdraftOnPaidWallet(string $walletId): void
    {
        $wallet = $this->wallets()->where('id', $walletId)->first(['overdraft_limit', 'balance']);

        if ($wallet === null || (int) $wallet->overdraft_limit === 0) {
            return;
        }

        $limit = max(0, -(int) $wallet->balance);

        if ($limit === (int) $wallet->overdraft_limit) {
            return;
        }

        $this->wallets()->where('id', $walletId)->update(['overdraft_limit' => $limit, 'updated_at' => Date::now()]);

        $this->audit->recordChange(
            action: 'token_wallet.overdraft_changed',
            resourceType: 'token_wallet',
            resourceId: $walletId,
            actor: $this->actors->actor(),
            before: ['overdraft_limit' => (int) $wallet->overdraft_limit],
            after: ['overdraft_limit' => $limit],
        );
    }

    /**
     * Take the tokens from the oldest lots first (specifikáció 16.2).
     *
     * Recorded rather than inferred. "The oldest tokens expire" is only true
     * if something knows which lot each consumption came from — otherwise the
     * expiry job is guessing from two totals, and a customer who bought twice
     * loses the wrong ones.
     */
    private function allocate(string $transactionId, string $walletId, int $tokens, Carbon $asOf, int $coverable): void
    {
        $remaining = $tokens;

        foreach ($this->openLots($walletId, $asOf) as $lot) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, (int) $lot->remaining);

            $this->allocateFromLot($transactionId, $walletId, (string) $lot->id, $take, 'consumption');

            $remaining -= $take;
        }

        // What is left is overdraft: spent against tokens nobody has bought
        // yet. It has no lot, and saying so by writing nothing is better than
        // inventing one — the next purchase does not retroactively become the
        // source of a consumption that preceded it.
        //
        // But only as much as the lots could NOT cover. Anything more means
        // the cover check and the lots disagreed, and the consumption would be
        // left uncovered while its tokens sat on a lot — to be written off a
        // second time as expiry revenue. Refused whole instead: a server
        // error is recoverable, a double charge in the ledger is not.
        $allowedUncovered = $tokens - min($tokens, $coverable);

        if ($remaining > $allowedUncovered) {
            throw new RuntimeException(
                "Token allocation for wallet {$walletId} left {$remaining} uncovered where at most {$allowedUncovered} may be overdraft."
            );
        }
    }

    /**
     * Allocate earlier, unbacked consumptions against a new lot.
     *
     * Oldest first, like everything else here: the debt incurred first is the
     * one the new tokens pay.
     */
    private function settleOverdraft(string $walletId, string $lotId, int $available): void
    {
        foreach ($this->unbackedConsumptions($walletId) as $consumption) {
            if ($available <= 0) {
                break;
            }

            $owed = (int) $consumption->unallocated;
            $take = min($available, $owed);

            $this->allocateFromLot((string) $consumption->id, $walletId, $lotId, $take, 'consumption');

            $available -= $take;
        }
    }

    /**
     * Consumptions with tokens nothing has paid for yet.
     *
     * @return list<object{id: string, unallocated: int|string}>
     */
    private function unbackedConsumptions(string $walletId): array
    {
        /** @var list<object{id: string, unallocated: int|string}> $rows */
        $rows = $this->transactions()
            ->where('wallet_id', $walletId)
            ->where('kind', 'consumption')
            ->selectRaw(
                '-token_transactions.amount - coalesce((
                    select sum(a.amount) from token_allocations a where a.transaction_id = token_transactions.id
                 ), 0) as unallocated, token_transactions.id'
            )
            ->orderBy('token_transactions.sequence')
            ->get()
            ->filter(fn (object $row): bool => (int) $row->unallocated > 0)
            ->values()
            ->all();

        return $rows;
    }

    /**
     * Lots with tokens still on them, oldest first.
     *
     * @return list<object{id: string, remaining: int|string}>
     */
    private function openLots(string $walletId, Carbon $asOf): array
    {
        /** @var list<object{id: string, remaining: int|string}> $lots */
        $lots = $this->transactions()
            ->where('wallet_id', $walletId)
            ->where('kind', 'purchase')
            // Never an expired lot, even one the lapse could not write off:
            // its tokens are not the customer's to spend (specifikáció 16.2).
            // The same inclusive boundary as the sweep: expired AT its time.
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $asOf))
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

        $this->wallets()->where('id', $walletId)->update([
            'low_balance_announced' => true,
            'updated_at' => Date::now(),
        ]);

        $this->outbox->record(new OutboxEvent('token.balance_low', [
            'wallet_id' => $walletId,
            'customer_id' => (string) $wallet->customer_id,
            'balance' => $balance,
            'threshold' => (int) $threshold,
        ]));
    }

    /**
     * Whether this key named a consumption whose details were compacted away
     * (HUMAN-QUEUE #54). Such a key was used — the use is in the balance —
     * and a retry must not deduct a second time.
     */
    private function wasCompacted(string $consumptionKey): bool
    {
        // A tenant nothing was ever compacted for needs no digest at all — and
        // so no dependency on the reference secret for a plain consumption.
        if (! $this->database->connection()->table('token_compacted_keys')->where('tenant_id', $this->tenants->id())->exists()) {
            return false;
        }

        return $this->database->connection()->table('token_compacted_keys')
            ->whereIn('key_digest', array_values($this->digests->underEveryKey($this->tenants->id(), self::COMPACTED_KEY_SCOPE, $consumptionKey)))
            ->exists();
    }

    private function compacted(string $consumptionKey): ConsumptionKeyReused
    {
        return new ConsumptionKeyReused($consumptionKey, 'a consumption whose details have since been compacted');
    }

    private function write(
        string $walletId,
        int $amount,
        string $kind,
        ?string $consumptionKey = null,
        ?string $reference = null,
        ?Carbon $expiresAt = null,
        ?Money $value = null,
        ?string $billingDocumentId = null,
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
            'value_minor' => $value?->amountMinor,
            'value_currency' => $value?->currency->code,
            'billing_document_id' => $billingDocumentId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return new TokenMovement($id, $walletId, $amount, $kind, $consumptionKey);
    }

    /**
     * Record that `$tokens` left lot `$lotId` for movement `$transactionId` —
     * and, for a PAID lot, what that released of its value (M6.4b).
     *
     * The value is the standing value's share, split by largest remainder as
     * [taken, still on the lot], kept in step with the lot as a whole
     * (`keptInStep()`). The allocation that empties the lot takes whatever
     * value is left, so a lot releases exactly its N. Read under the wallet's lock, which every caller holds.
     *
     * A released value goes to the ledger as `tokens.consumed` or
     * `tokens.expired`, with an id derived from the allocation's: a replay
     * books it once.
     */
    private function allocateFromLot(string $transactionId, string $walletId, string $lotId, int $tokens, string $release): ?int
    {
        $now = Date::now();
        $allocationId = (string) Str::uuid();
        $lot = $this->transactions()->where('id', $lotId)->first(['amount', 'value_minor', 'value_currency', 'billing_document_id']);
        $value = null;
        $currency = null;
        $documentId = null;

        if ($lot !== null && $lot->value_minor !== null) {
            $currency = (string) $lot->value_currency;
            $documentId = (string) $lot->billing_document_id;

            /** @var object{taken: int|string|null, released: int|string|null} $spent */
            $spent = $this->allocations()->where('lot_id', $lotId)
                ->selectRaw('coalesce(sum(amount), 0) as taken, coalesce(sum(value_minor), 0) as released')
                ->first();

            $standingTokens = (int) $lot->amount - (int) $spent->taken;
            $standingValue = (int) $lot->value_minor - (int) $spent->released;

            if ($tokens > $standingTokens || $standingValue < 0) {
                throw new RuntimeException("Token lot {$lotId} has {$standingTokens} token(s) standing; {$tokens} cannot leave it.");
            }

            $value = $tokens === $standingTokens
                ? $standingValue
                : $this->keptInStep(
                    Allocator::largestRemainder($standingValue, [$tokens, $standingTokens - $tokens])[0],
                    (int) $lot->value_minor,
                    (int) $lot->amount,
                    (int) $spent->taken + $tokens,
                    (int) $spent->released,
                );
        }

        $this->allocations()->insert([
            'id' => $allocationId,
            'tenant_id' => $this->tenants->id(),
            'transaction_id' => $transactionId,
            'lot_id' => $lotId,
            'amount' => $tokens,
            'value_minor' => $value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($value === null) {
            // An unpriced lot — a grant with no money behind it — releases
            // nothing to book.
            return null;
        }

        if ($release === 'revocation') {
            // Taken back for a credit note, which reverses the liability
            // itself (`token_package.credited`). Booking it here too would
            // release the same value to revenue.
            return $value;
        }

        $payload = [
            'wallet_id' => $walletId,
            'lot_id' => $lotId,
            'billing_document_id' => $documentId,
            'tokens' => $tokens,
            'amount_minor' => $value,
            'currency' => $currency,
            'occurred_at' => $now->toIso8601String(),
        ];
        $eventId = Uuid::uuid5(self::RELEASE_NAMESPACE, $allocationId)->toString();

        // The names literally: the contract test that every ledger mapping
        // has a producer reads `new OutboxEvent('…'`.
        $this->outbox->record($release === 'expiry'
            ? new OutboxEvent('tokens.expired', $payload, $eventId)
            : new OutboxEvent('tokens.consumed', $payload, $eventId));

        return $value;
    }

    /**
     * `$share`, held to what everything taken so far is worth (M6.17).
     *
     * A share under half a minor unit rounds to nothing, and used up one token
     * at a time EVERY share does: a lot 96% spent would still stand at its
     * full value, earn no revenue, and be credited at the full price. So the
     * total released stays within one minor unit of the exact part,
     * `N × gone / amount`: never below it rounded down, never above it rounded
     * up. A share that keeps within that is left as it is; one whose roundings
     * have added up past it — at any price per token — is brought back.
     *
     * Never negative: a lot that released too much before this rule waits for
     * its tokens to catch up.
     */
    private function keptInStep(int $share, int $value, int $amount, int $gone, int $released): int
    {
        $exact = bcmul((string) $value, (string) $gone, 0);
        $atLeast = (int) bcdiv($exact, (string) $amount, 0);
        $atMost = bcmod($exact, (string) $amount, 0) === '0' ? $atLeast : $atLeast + 1;

        return max(0, min(max($share, $atLeast - $released), $atMost - $released));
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
        return TokenWalletRows::wallet($row);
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
