<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateLinkExhausted;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateLinkKeyReused;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateLinkView;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOpening;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOrigin;
use App\Modules\Payments\Domain\CardUpdate\CardUpdatePage;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateUnavailable;
use App\Modules\Payments\Domain\CardUpdate\IssuedCardUpdateLink;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Payments\Domain\Gateway\CheckoutStatus;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The hosted card update link on PostgreSQL (M7.6, ADR 0007). See the contract.
 *
 * The provider's page is the existing hosted checkout ({@see Checkouts}): this
 * class only decides which checkout a link may open and which completed
 * checkout may use it. The card, the mandate and the read-back are the
 * checkout's; the link adds the binding — the checkout THIS link opened, its
 * world, its customer, and the provider customer the read-back named.
 */
final readonly class DatabaseCardUpdateLinks implements CardUpdateLinks
{
    /** A subscription still waiting for its first card is the checkout's job, not a card update's. */
    private const NOT_STARTED = [SubscriptionState::Incomplete, SubscriptionState::IncompleteExpired];

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Tenants $tenant,
        private Subscriptions $subscriptions,
        private Catalogue $catalogue,
        private BillingDocuments $documents,
        private Checkouts $checkouts,
        private PublicLinkRoutes $routes,
        private Outbox $outbox,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Repository $config,
    ) {}

    public function issue(
        string $subscriptionId,
        CardUpdateOrigin $origin,
        ?string $billingDocumentId = null,
        ?string $locale = null,
        ?string $requestKey = null,
        ?string $requestHash = null,
    ): IssuedCardUpdateLink {
        if ($requestKey !== null && ($existing = $this->table()->where('request_key', $requestKey)->first()) !== null) {
            if ($existing->request_hash !== $requestHash) {
                throw CardUpdateLinkKeyReused::make();
            }

            return new IssuedCardUpdateLink($this->view($existing), null);
        }

        if ($this->tenant->isOffboarded()) {
            throw CardUpdateUnavailable::make();
        }

        $token = OpaqueToken::generate();
        $id = (string) Str::uuid();
        $now = Carbon::now();
        $expiresAt = $now->copy()->addHours(max(1, (int) $this->config->get('ventpay.payments.card_update.link_hours', 72)));
        $actor = $this->actors->actor();
        $by = $actor->type.':'.($actor->id ?? '');

        try {
            $this->database->connection()->transaction(function () use ($id, $token, $subscriptionId, $origin, $billingDocumentId, $locale, $requestKey, $requestHash, $now, $expiresAt, $by): void {
                // Under the subscription's lock: two concurrent issues run one
                // after the other, so the second revokes the first and never
                // leaves two live addresses.
                $subscription = $this->subscriptions->lockAndFind($subscriptionId);

                if (in_array($subscription->state, self::NOT_STARTED, true)) {
                    throw CardUpdateUnavailable::make();
                }

                // ADR 0007: one live link per subscription; a new one revokes
                // the old (which then answers as unknown).
                $live = $this->table()->where('subscription_id', $subscription->id)
                    ->whereNull('used_at')->whereNull('revoked_at')->pluck('id')->all();

                foreach ($live as $old) {
                    $this->withdraw((string) $old, 'superseded', $by, $now);
                }

                $this->table()->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'livemode' => $this->tenants->mode()->isLive(),
                    'customer_id' => $subscription->customerId,
                    'subscription_id' => $subscription->id,
                    'billing_document_id' => $billingDocumentId,
                    'token_hash' => $token->hash(),
                    'origin' => $origin->value,
                    'locale' => $locale,
                    'expires_at' => $expiresAt,
                    'created_by' => $by,
                    'request_key' => $requestKey,
                    'request_hash' => $requestHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->routes->register(self::KIND, $token, $id, $expiresAt);

                // No token, no address.
                $this->audit->record(
                    action: 'card_update_link.created',
                    resourceType: 'card_update_link',
                    resourceId: $id,
                    actor: $this->actors->actor(),
                    changes: [
                        'subscription_id' => $subscription->id,
                        'customer_id' => $subscription->customerId,
                        'origin' => $origin->value,
                        'billing_document_id' => $billingDocumentId,
                        'expires_at' => $expiresAt->toIso8601ZuluString(),
                    ],
                );
            });
        } catch (UniqueConstraintViolationException $race) {
            // The same key, issued concurrently: the first one's link.
            $existing = $requestKey === null ? null : $this->table()->where('request_key', $requestKey)->first();

            if ($existing === null) {
                throw $race;
            }

            return new IssuedCardUpdateLink($this->view($existing), null);
        }

        return new IssuedCardUpdateLink(
            $this->view($this->table()->where('id', $id)->first() ?? throw CardUpdateUnavailable::make()),
            $this->base().'/p/card/'.$token->value,
        );
    }

    public function page(string $token): ?CardUpdatePage
    {
        return $this->onLink($token, function (object $row): CardUpdatePage {
            $state = $this->stateOf($row);

            if ($state === 'open') {
                // A count, not an audit entry (ADR 0007).
                $this->table()->where('id', $row->id)->update([
                    'open_count' => $this->database->connection()->raw('open_count + 1'),
                    'last_opened_at' => Carbon::now(),
                ]);
            }

            return $this->pageOf($row, $state);
        });
    }

    public function open(string $token): ?CardUpdateOpening
    {
        return $this->onLink($token, function (object $row): ?CardUpdateOpening {
            /** @var array{0: string, 1: object|null, 2: int} $claimed */
            $claimed = $this->database->connection()->transaction(function () use ($row): array {
                $locked = $this->table()->where('id', $row->id)->lockForUpdate()->first();

                if ($locked === null || $locked->revoked_at !== null) {
                    return ['gone', null, 0];
                }

                $state = $this->stateOf($locked);

                if ($state !== 'open') {
                    return [$state, $locked, 0];
                }

                $count = (int) $locked->checkout_count;

                if ($count >= max(1, (int) $this->config->get('ventpay.payments.card_update.max_checkouts', 10))) {
                    throw CardUpdateLinkExhausted::make();
                }

                // Counted before the provider is asked: a page that failed
                // half-way still spends one, so the link stays bounded.
                $this->table()->where('id', $locked->id)->update(['checkout_count' => $count + 1, 'updated_at' => Carbon::now()]);

                return ['open', $locked, $count + 1];
            });

            [$state, $locked, $sequence] = $claimed;

            if ($locked === null) {
                return null;
            }

            if ($state !== 'open') {
                return new CardUpdateOpening($this->pageOf($locked, $state), null);
            }

            $reference = self::CLIENT_REFERENCE_PREFIX.$locked->id;

            // The provider's own page, through the existing capability. The
            // key is the link's and the page's ordinal — never random (ADR
            // 0007); the return addresses carry no token.
            $checkout = $this->checkouts->start(
                (string) $locked->customer_id,
                $this->base().'/p/card/done',
                $this->base().'/p/card/canceled',
                $reference,
                $reference.':'.$sequence,
            );

            $customerReference = $this->database->connection()->table('checkout_sessions')
                ->where('id', $checkout->id)->value('gateway_customer_reference');

            // The page this link opened last is the one that may use it. The
            // provider was asked outside the lock, so two presses can answer
            // in either order: only the press whose sequence is still the
            // link's latest binds (`checkout_count` = this sequence), in one
            // conditional write. A press overtaken while it waited binds
            // nothing — otherwise the late answer would rebind the link to
            // the page the customer is NOT finishing, the card would be saved
            // and the link never used (PR #180 review, BLOCKING 1).
            $bound = $this->table()->where('id', $locked->id)
                ->where('checkout_count', $sequence)
                ->whereNull('used_at')->whereNull('revoked_at')
                ->update([
                    'setup_session_id' => $checkout->id,
                    'gateway_customer_id' => $customerReference,
                    'updated_at' => Carbon::now(),
                ]);

            if ($bound !== 1) {
                $current = $this->table()->where('id', $locked->id)->first();

                if ($current === null || $current->revoked_at !== null) {
                    // Withdrawn while the provider was being asked.
                    return null;
                }

                // Overtaken by a later press (the customer follows that one),
                // or used meanwhile: the page again, in its current state —
                // no provider address handed out for a page that cannot use
                // the link.
                return new CardUpdateOpening($this->pageOf($current, $this->stateOf($current)), null);
            }

            if ($checkout->hostedUrl === null) {
                return null;
            }

            return new CardUpdateOpening($this->pageOf($locked, 'open'), $checkout->hostedUrl);
        });
    }

    public function complete(string $checkoutId, string $clientReference): bool
    {
        if (! str_starts_with($clientReference, self::CLIENT_REFERENCE_PREFIX)) {
            return false;
        }

        $linkId = substr($clientReference, strlen(self::CLIENT_REFERENCE_PREFIX));

        if (! Str::isUuid($linkId) || ! Str::isUuid($checkoutId)) {
            return false;
        }

        return (bool) $this->database->connection()->transaction(function () use ($linkId, $checkoutId): bool {
            // Row-level security answers for the tenant AND the world: a link
            // of the other world is not here at all.
            $link = $this->table()->where('id', $linkId)->lockForUpdate()->first();

            if ($link === null || (bool) $link->livemode !== $this->tenants->mode()->isLive()) {
                return false;
            }

            if ($link->used_at !== null || $link->revoked_at !== null) {
                return false;
            }

            if ($link->setup_session_id !== $checkoutId) {
                // A page this link opened earlier and then replaced, finished
                // late: the card is the checkout's and is saved; the link is
                // bound to its latest page and stays.
                Log::warning('A card update link was not used: the completed checkout is not the page it opened last.', [
                    'card_update_link' => $linkId,
                    'checkout_id' => $checkoutId,
                ]);

                return false;
            }

            $checkout = $this->database->connection()->table('checkout_sessions')->where('id', $checkoutId)->first();

            $matches = $checkout !== null
                && (string) $checkout->status === CheckoutStatus::Complete->value
                && (string) $checkout->customer_id === (string) $link->customer_id
                && $checkout->payment_method_id !== null
                && $link->gateway_customer_id !== null
                // The customer the provider's read-back named, not the
                // webhook's word (4th prohibition).
                && $checkout->confirmed_customer_reference === $link->gateway_customer_id;

            if (! $matches) {
                Log::warning('A card update link was not used: the confirmed checkout does not match the link\'s customer.', [
                    'card_update_link' => $linkId,
                    'checkout_id' => $checkoutId,
                ]);

                return false;
            }

            $now = Carbon::now();

            // Atomic: one row affected is the one that used it.
            $used = $this->table()->where('id', $linkId)->whereNull('used_at')->whereNull('revoked_at')->update([
                'used_at' => $now,
                'payment_method_id' => $checkout->payment_method_id,
                'updated_at' => $now,
            ]);

            if ($used !== 1) {
                return false;
            }

            // Internal, not published: whoever chases the debt asks again.
            $this->outbox->recordOnce(new OutboxEvent('card_update_link.used', [
                'card_update_link_id' => $linkId,
                'subscription_id' => (string) $link->subscription_id,
                'customer_id' => (string) $link->customer_id,
                'payment_method_id' => (string) $checkout->payment_method_id,
            ]), 'card_update_link.used:'.$linkId);

            $this->audit->record(
                action: 'card_update_link.used',
                resourceType: 'card_update_link',
                resourceId: $linkId,
                actor: AuditActor::system(),
                changes: [
                    'subscription_id' => (string) $link->subscription_id,
                    'checkout_id' => $checkoutId,
                    'payment_method_id' => (string) $checkout->payment_method_id,
                ],
            );

            return true;
        });
    }

    public function revokeForCustomer(string $customerId, string $reason): int
    {
        if (! Str::isUuid($customerId)) {
            return 0;
        }

        return (int) $this->database->connection()->transaction(function () use ($customerId, $reason): int {
            $actor = $this->actors->actor();
            $by = $actor->type.':'.($actor->id ?? '');
            $now = Carbon::now();
            $live = $this->table()->where('customer_id', $customerId)
                ->whereNull('used_at')->whereNull('revoked_at')->lockForUpdate()->pluck('id')->all();

            foreach ($live as $id) {
                $this->withdraw((string) $id, $reason, $by, $now);
            }

            return count($live);
        });
    }

    private function withdraw(string $id, string $reason, string $by, Carbon $now): void
    {
        $this->table()->where('id', $id)->whereNull('used_at')->whereNull('revoked_at')->update([
            'revoked_at' => $now,
            'revoke_reason' => $reason,
            'revoked_by_sub' => $by,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'card_update_link.revoked',
            resourceType: 'card_update_link',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: ['reason' => $reason],
        );
    }

    private function pageOf(object $row, string $state): CardUpdatePage
    {
        $subscription = $this->subscriptions->find((string) $row->subscription_id);
        $amountDue = null;

        if ($state === 'open' && $row->billing_document_id !== null) {
            $outstanding = $this->documents->find((string) $row->billing_document_id)->outstanding();
            $amountDue = $outstanding->amountMinor > 0 ? $outstanding : null;
        }

        return new CardUpdatePage(
            state: $state,
            merchantName: $this->tenant->name(),
            planName: $this->catalogue->plan($this->catalogue->version($subscription->planVersionId)->planId)->name,
            amountDue: $amountDue,
            locale: $row->locale === null ? null : (string) $row->locale,
            livemode: (bool) $row->livemode,
        );
    }

    private function stateOf(object $row): string
    {
        if ($row->used_at !== null) {
            return 'used';
        }

        return Carbon::parse((string) $row->expires_at)->isPast() ? 'expired' : 'open';
    }

    private function view(object $row): CardUpdateLinkView
    {
        $status = match (true) {
            $row->revoked_at !== null => 'revoked',
            default => $this->stateOf($row) === 'open' ? 'active' : $this->stateOf($row),
        };

        return new CardUpdateLinkView(
            id: (string) $row->id,
            subscriptionId: (string) $row->subscription_id,
            customerId: (string) $row->customer_id,
            origin: CardUpdateOrigin::from((string) $row->origin),
            status: $status,
            expiresAt: Carbon::parse((string) $row->expires_at)->toDateTimeImmutable(),
            createdAt: Carbon::parse((string) $row->created_at)->toDateTimeImmutable(),
            usedAt: $row->used_at === null ? null : Carbon::parse((string) $row->used_at)->toDateTimeImmutable(),
        );
    }

    /**
     * Resolves the token to its tenant and world and runs inside them. Null
     * for an unknown token, a revoked link, a tenant that has left, and a
     * live link while live payments are off — none of them told apart.
     *
     * @template T
     *
     * @param  Closure(object): T  $run
     * @return T|null
     */
    private function onLink(string $token, Closure $run): mixed
    {
        $route = $this->routes->resolve(self::KIND, $token);

        if ($route === null || ($route->mode->isLive() && $this->config->get('ventpay.live.payments') !== true)) {
            return null;
        }

        return $this->tenants->runFor($route->tenantId, function () use ($route, $run): mixed {
            if ($this->tenant->isOffboarded()) {
                return null;
            }

            $row = $this->table()->where('id', $route->resourceId)->first();

            return $row === null || $row->revoked_at !== null ? null : $run($row);
        }, $route->mode);
    }

    private function base(): string
    {
        return rtrim((string) $this->config->get('app.url'), '/');
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('card_update_links');
    }
}
