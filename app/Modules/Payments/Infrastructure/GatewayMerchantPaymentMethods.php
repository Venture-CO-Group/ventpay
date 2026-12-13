<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\CardBrand;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentMethodPage;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentMethodView;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * A guest's cards saved at a merchant (Connect V4b, ADR 0012 12.3).
 *
 * Detaching is the guest's way out of the mandate: it is revoked HERE first,
 * in one transaction with the card — from then on nothing of ventPay's
 * charges it, whatever the provider says — and the card is detached at the
 * provider after, with its own key. A provider that does not answer leaves a
 * card nobody can charge through ventPay; `provider_detached_at` stays empty
 * and the sweeper detaches it again with the same key.
 */
final readonly class GatewayMerchantPaymentMethods implements MerchantPaymentMethods
{
    public function __construct(
        private DatabaseManager $database,
        private GatewayFactory $gateways,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Repository $config,
    ) {}

    public function forCustomer(string $merchantId, string $customerId, ?string $cursor = null, int $limit = 50): MerchantPaymentMethodPage
    {
        $after = KeysetCursor::decode($cursor);

        if ($cursor !== null && $after === null) {
            throw new InvalidArgumentException('The cursor is not one this API issued.');
        }

        if (! Str::isUuid($merchantId) || ! Str::isUuid($customerId)) {
            return new MerchantPaymentMethodPage([], null);
        }

        // One query: the card and its mandate together (no N+1).
        $rows = $this->table('merchant_payment_methods as m')
            ->join('merchant_mandates as d', 'd.id', '=', 'm.mandate_id')
            ->where('m.merchant_id', $merchantId)
            ->where('m.customer_id', $customerId)
            ->whereNull('m.detached_at')
            ->whereNull('d.revoked_at')
            // A platform card ventPay cloned here counts once the provider
            // confirmed it attached (V6b); before that it is nothing to list.
            ->where(fn (Builder $q) => $q->where('m.scope', 'merchant')->orWhereNotNull('m.provider_attached_at'))
            // A mandate still pending its first successful charge is no mandate yet.
            ->whereNull('d.pending_since')
            ->when($after !== null, fn (Builder $q) => $q->whereRaw('(m.created_at, m.id) > (?, ?)', $after?->boundary() ?? []))
            ->orderBy('m.created_at')
            ->orderBy('m.id')
            ->limit($limit + 1)
            ->get(['m.id', 'm.scope', 'm.brand', 'm.last4', 'm.exp_month', 'm.exp_year', 'm.created_at', 'd.accepted_at'])
            ->all();

        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new MerchantPaymentMethodPage(
            methods: array_map(fn (object $row): MerchantPaymentMethodView => new MerchantPaymentMethodView(
                id: (string) $row->id,
                scope: (string) $row->scope,
                brand: CardBrand::from((string) $row->brand),
                last4: (string) $row->last4,
                expMonth: (int) $row->exp_month,
                expYear: (int) $row->exp_year,
                mandateRecordedAt: new DateTimeImmutable((string) $row->accepted_at),
            ), $rows),
            nextCursor: $more && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function detach(string $merchantId, string $customerId, string $paymentMethodId): bool
    {
        if (! Str::isUuid($merchantId) || ! Str::isUuid($customerId) || ! Str::isUuid($paymentMethodId)) {
            return false;
        }

        $this->assertConnectAllowed();

        $card = $this->revoke(
            fn (Builder $q) => $q->where('id', $paymentMethodId)->where('merchant_id', $merchantId)->where('customer_id', $customerId),
            'guest',
        );

        if ($card === null) {
            return false;
        }

        $this->detachAtProvider($card);

        return true;
    }

    public function revokeForFraud(string $paymentMethodId): void
    {
        $this->assertConnectAllowed();

        $card = $this->revoke(fn (Builder $q) => $q->where('id', $paymentMethodId), 'card_stolen_or_fraudulent');

        if ($card !== null) {
            Log::warning('A saved card was refused as stolen or fraudulent; its mandate is revoked and the card detached.', [
                'merchant_payment_method_id' => $paymentMethodId,
            ]);
            $this->detachAtProvider($card);
        }
    }

    public function abandonPending(string $methodId, string $why): bool
    {
        if (! Str::isUuid($methodId)) {
            return false;
        }

        $this->assertConnectAllowed();

        $reused = $this->database->connection()->transaction(function () use ($methodId, $why): ?bool {
            $card = $this->table('merchant_payment_methods')->where('id', $methodId)->whereNull('detached_at')
                ->whereNotNull('pending_mandate_id')->lockForUpdate()->first();

            if ($card === null) {
                return null;
            }

            // A reused, already active card: only the NEW, pending consent goes. The card
            // and the older mandate in force are the guest's, whoever failed this attempt.
            $now = Carbon::now();
            $this->table('merchant_mandates')->where('id', $card->pending_mandate_id)->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);
            $this->table('merchant_payment_methods')->where('id', $methodId)->update(['pending_mandate_id' => null, 'updated_at' => $now]);
            $this->audit->record(
                action: 'merchant_mandate.revoked',
                resourceType: 'merchant_mandate',
                resourceId: (string) $card->pending_mandate_id,
                actor: $this->actors->actor(),
                changes: ['merchant_id' => (string) $card->merchant_id, 'by' => $why, 'card_kept' => true],
            );

            return true;
        });

        if ($reused === true) {
            // The state is decided; only now is the guest's open challenge ended (best effort).
            $this->cancelOpenChallenges($methodId);

            return true;
        }

        $card = $this->revoke(
            fn (Builder $q) => $q->where('id', $methodId)->whereIn('mandate_id', $this->table('merchant_mandates')->whereNotNull('pending_since')->select('id')),
            $why,
        );

        if ($card === null) {
            return false;
        }

        // The intent would otherwise save a card ventPay has just stopped answering for.
        $this->cancelOpenChallenges($methodId);
        $this->detachAtProvider($card);

        return true;
    }

    /** A guest-present charge waiting for the guest's challenge on this card: canceled at the provider. */
    private function cancelOpenChallenges(string $methodId): void
    {
        $open = $this->table('merchant_payments')->where('payment_method_id', $methodId)->where('guest_present', true)
            ->where('status', 'requires_action')->whereNotNull('intent_reference')->whereNotNull('account_reference')
            ->get(['id', 'provider', 'account_reference', 'intent_reference']);

        foreach ($open as $payment) {
            try {
                $this->gatewayFor((string) $payment->provider)->cancelMerchantIntent(
                    (string) $payment->account_reference,
                    (string) $payment->intent_reference,
                    "merchant-payment:{$payment->id}:cancel-intent",
                );
            } catch (Throwable $e) {
                Log::warning('The open challenge of an abandoned cloned card could not be canceled at the provider.', ['merchant_payment_id' => (string) $payment->id, 'exception' => $e::class]);
            }
        }
    }

    public function sweepPending(): int
    {
        $cutoff = Carbon::now()->subMinutes(max(1, (int) $this->config->get('ventpay.connect.pending_clone_minutes', 120)));
        $open = ['processing', 'requires_payment_method', 'requires_action'];
        $ended = ['failed', 'canceled', 'expired'];

        $ids = $this->table('merchant_payment_methods as m')
            // The mandate that is pending: the card's own, or — on a reused, active card — the newer one waiting.
            ->join('merchant_mandates as d', fn ($j) => $j->on('d.id', '=', $this->database->connection()->raw('coalesce(m.pending_mandate_id, m.mandate_id)')))
            ->where('m.scope', 'platform')
            ->whereNull('m.detached_at')
            ->whereNotNull('d.pending_since')
            // Money may still be on its way: not the sweeper's to cut off.
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('merchant_payments as p')
                ->whereColumn('p.payment_method_id', 'm.id')->where('p.status', 'processing'))
            // Only the attempt of THIS pending consent counts: on a reused, active card an older,
            // failed or finished payment says nothing about the new first charge.
            ->where(fn (Builder $q) => $q->where('d.pending_since', '<', $cutoff)
                ->orWhereExists(fn (Builder $e) => $e->selectRaw('1')->from('merchant_payments as p')
                    ->whereColumn('p.payment_method_id', 'm.id')->whereColumn('p.created_at', '>=', 'd.pending_since')->whereIn('p.status', $ended))
                ->orWhereNotExists(fn (Builder $e) => $e->selectRaw('1')->from('merchant_payments as p')
                    ->whereColumn('p.payment_method_id', 'm.id')->whereColumn('p.created_at', '>=', 'd.pending_since')->whereIn('p.status', $open)))
            ->orderBy('m.created_at')->orderBy('m.id')
            ->pluck('m.id')->all();

        $abandoned = 0;

        foreach ($ids as $id) {
            $abandoned += $this->abandonPending((string) $id, 'first_charge_not_succeeded') ? 1 : 0;
        }

        return $abandoned;
    }

    public function revokeClonesOf(string $platformPaymentMethodId, string $by): int
    {
        if (! Str::isUuid($platformPaymentMethodId)) {
            return 0;
        }

        $ids = $this->table('merchant_payment_methods')
            ->where('cloned_from_payment_method_id', $platformPaymentMethodId)
            ->whereNull('detached_at')
            ->pluck('id')->all();

        $revoked = 0;

        foreach ($ids as $id) {
            $card = $this->revoke(fn (Builder $q) => $q->where('id', (string) $id), $by);

            if ($card !== null) {
                $this->detachAtProvider($card);
                $revoked++;
            }
        }

        return $revoked;
    }

    public function revokePlatformCards(string $merchantId, bool $providerReachable): int
    {
        if (! Str::isUuid($merchantId)) {
            return 0;
        }

        // In the caller's transaction (the merchant's own state change): the
        // cards go with the merchant or not at all. Only the cards ventPay
        // cloned — the guest's own saved ones at the merchant are the merchant's.
        $cards = $this->table('merchant_payment_methods')
            ->where('merchant_id', $merchantId)
            ->where('scope', 'platform')
            ->whereNull('detached_at')
            ->lockForUpdate()
            ->get();

        $now = Carbon::now();

        foreach ($cards as $card) {
            $this->table('merchant_payment_methods')->where('id', $card->id)->update([
                'detached_at' => $now,
                // Nothing to call at an account that is gone; otherwise the sweeper detaches.
                'provider_detached_at' => $providerReachable ? null : $now,
                'updated_at' => $now,
            ]);
            $this->table('merchant_mandates')->whereIn('id', array_filter([$card->mandate_id, $card->pending_mandate_id]))->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);

            $this->audit->record(
                action: 'merchant_payment_method.detached',
                resourceType: 'merchant_payment_method',
                resourceId: (string) $card->id,
                actor: $this->actors->actor(),
                changes: ['merchant_id' => $merchantId, 'mandate_revoked' => true, 'by' => 'merchant_offboarded'],
            );
        }

        if (! $providerReachable) {
            // A card an earlier step (the merchant's rejection) left for the
            // sweeper has nothing to be detached from either, now.
            $this->table('merchant_payment_methods')
                ->where('merchant_id', $merchantId)->where('scope', 'platform')
                ->whereNotNull('detached_at')->whereNull('provider_detached_at')
                ->update(['provider_detached_at' => $now, 'updated_at' => $now]);
        }

        return $cards->count();
    }

    public function sweep(): array
    {
        $counts = ['detached' => 0, 'attention' => 0, 'failed' => 0];

        $pending = $this->table('merchant_payment_methods')
            ->whereNotNull('detached_at')
            ->whereNull('provider_detached_at')
            ->whereNull('needs_attention_at')
            ->orderBy('detached_at')
            ->orderBy('id')
            ->get();

        foreach ($pending as $card) {
            $counts[$this->detachAtProvider($card)]++;
        }

        return $counts;
    }

    /**
     * Revokes the mandate and detaches the card here, in one transaction;
     * null when there is no such attached card.
     *
     * @param  callable(Builder): Builder  $which
     */
    private function revoke(callable $which, string $by): ?object
    {
        return $this->database->connection()->transaction(function () use ($which, $by): ?object {
            $card = $which($this->table('merchant_payment_methods'))
                ->whereNull('detached_at')
                ->lockForUpdate()
                ->first();

            if ($card === null) {
                return null;
            }

            $now = Carbon::now();
            $this->table('merchant_payment_methods')->where('id', $card->id)->update(['detached_at' => $now, 'updated_at' => $now]);
            $this->table('merchant_mandates')->whereIn('id', array_filter([$card->mandate_id, $card->pending_mandate_id]))->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);

            $this->audit->record(
                action: 'merchant_payment_method.detached',
                resourceType: 'merchant_payment_method',
                resourceId: (string) $card->id,
                actor: $this->actors->actor(),
                changes: ['merchant_id' => (string) $card->merchant_id, 'mandate_revoked' => true, 'by' => $by],
            );

            return $card;
        });
    }

    /**
     * The provider side, with the card's own key. A failure is logged for
     * the sweeper, never undone here: the card is revoked either way.
     *
     * @return 'detached'|'attention'|'failed'
     */
    private function detachAtProvider(object $card): string
    {
        $id = (string) $card->id;
        $link = $this->table('merchant_gateway_accounts')->where('merchant_id', $card->merchant_id)->first(['provider', 'account_reference']);

        if ($link === null) {
            return $this->attention($id, 'A saved card was revoked here, but its merchant has no provider account to detach it from');
        }

        try {
            $this->gatewayFor((string) $link->provider)->detachMerchantPaymentMethod(
                (string) $link->account_reference,
                (string) $card->provider_reference,
                "merchant-payment-method:{$id}:detach",
            );
        } catch (GatewayRequestNotSent) {
            // Ours, before anything left — the same next time.
            return $this->attention($id, 'The provider detach of a saved card revoked here cannot be sent');
        } catch (GatewayCallFailed $e) {
            if (! in_array($e->failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)) {
                // The provider's definitive word — typically the card is not
                // attached any more. Asking again with the same key cannot
                // change it; the card is revoked here either way. One alert,
                // then done.
                // A clone that was never attached (a failed or abandoned first charge) has
                // nothing to detach: the refusal is expected, not an alert (V6b).
                $level = $card->provider_attached_at === null && $card->scope === 'platform' ? 'warning' : 'critical';
                Log::{$level}('The provider refused the detach of a saved card revoked here; not retried, a person may check the merchant\'s account.', [
                    'merchant_payment_method_id' => $id,
                    'failure' => $e->failure->value,
                ]);
                $this->markDetached($id);

                return 'detached';
            }

            Log::error('A saved card was revoked here but not detached at the provider; the sweeper tries again.', [
                'merchant_payment_method_id' => $id,
                'exception' => $e::class,
            ]);

            return 'failed';
        } catch (Throwable $e) {
            Log::error('A saved card was revoked here but not detached at the provider; the sweeper tries again.', [
                'merchant_payment_method_id' => $id,
                'exception' => $e::class,
            ]);

            return 'failed';
        }

        $this->markDetached($id);

        return 'detached';
    }

    /**
     * Not the machine's to finish: flagged once, alerted once, skipped by the
     * sweeper after. The card stays revoked here either way.
     */
    private function attention(string $id, string $why): string
    {
        $flagged = $this->table('merchant_payment_methods')->where('id', $id)->whereNull('needs_attention_at')
            ->update(['needs_attention_at' => Carbon::now(), 'updated_at' => Carbon::now()]) === 1;

        if ($flagged) {
            Log::critical("{$why}; a person decides.", ['merchant_payment_method_id' => $id]);
        }

        return $flagged ? 'attention' : 'failed';
    }

    private function markDetached(string $id): void
    {
        $this->table('merchant_payment_methods')->where('id', $id)->whereNull('provider_detached_at')
            ->update(['provider_detached_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    private function assertConnectAllowed(): void
    {
        if ($this->tenants->mode()->isLive() && $this->config->get('ventpay.live.connect') !== true) {
            throw ConnectNotLive::of('saved-card detach');
        }
    }

    private function gatewayFor(string $provider): ConnectGateway
    {
        $gateway = $this->gateways->make($provider);
        $gateway->capabilities()->require('connect');

        if (! $gateway instanceof ConnectGateway) {
            throw UnsupportedCapability::of('connect');
        }

        return $gateway;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
