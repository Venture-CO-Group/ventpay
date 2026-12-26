<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\Coupons\CouponNotApplicable;
use App\Modules\Catalog\Domain\Coupons\CouponTerms;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationChannel;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationDraft;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationOutcome;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationPage;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationReason;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationRequestView;
use App\Modules\Subscriptions\Domain\Cancellation\ClosingCharge;
use App\Modules\Subscriptions\Domain\Cancellation\IssuedCancellationSession;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferTerms;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferUnavailable;
use App\Modules\Subscriptions\Domain\Cancellation\SessionKeyReused;
use App\Modules\Subscriptions\Domain\Cancellation\SubscriptionNotCancellable;
use App\Modules\Subscriptions\Domain\Contracts\CancellationFlow;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The cancellation flow on PostgreSQL (ADR 0009). See the contract.
 *
 * The lifecycle and the discount are their owners' own calls —
 * `Subscriptions::cancel()` and `Coupons::redeem()` — inside this flow's
 * transaction, so a request row never says "cancelled" or "offer accepted"
 * for something that did not happen, and the other way round.
 */
final class DatabaseCancellationFlow implements CancellationFlow
{
    /** What the lifecycle's event history records, per channel (a code-like string, never free text). */
    private const LIFECYCLE_REASON = [
        'api' => 'requested via /v1 by the consumer app',
        'hosted' => 'requested on the hosted cancellation page',
        'admin' => 'requested in the admin',
    ];

    /** The states a hosted session is issued for: the page's sentences are true for these. */
    private const SESSION_STATES = [SubscriptionState::Trialing, SubscriptionState::Active, SubscriptionState::PastDue, SubscriptionState::Paused];

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Tenants $tenant,
        private readonly Subscriptions $subscriptions,
        private readonly Catalogue $catalogue,
        private readonly PriceResolver $prices,
        private readonly Coupons $coupons,
        private readonly Reasons $reasons,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly PublicLinkRoutes $routes,
        private readonly Repository $config,
    ) {}

    public function cancel(string $subscriptionId, bool $immediately, CancellationDraft $draft): SubscriptionRef
    {
        return $this->database->connection()->transaction(function () use ($subscriptionId, $immediately, $draft): SubscriptionRef {
            // Read under the subscription's lock: two concurrent cancels see
            // one another, and only the first writes a statistics row.
            $before = $this->subscriptions->lockAndFind($subscriptionId);

            // The lifecycle writes nothing for a second boundary cancellation;
            // neither does this — the statistics count customers, not retries.
            $alreadyEnding = ! $immediately && $before->cancelAtPeriodEnd && ! $before->state->isTerminal();

            $after = $this->subscriptions->cancel($before->id, $immediately, self::LIFECYCLE_REASON[$draft->channel->value]);

            if (! $alreadyEnding) {
                $id = (string) Str::uuid();
                $now = Carbon::now();

                $this->table()->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'livemode' => $this->tenants->mode()->isLive(),
                    'subscription_id' => $before->id,
                    'plan_id' => $this->planOf($before),
                    'channel' => $draft->channel->value,
                    'reason_code' => $draft->reason?->value,
                    'reason_ref' => $this->feedback($before->id, $draft),
                    'outcome' => CancellationOutcome::Cancelled->value,
                    'cancel_mode' => $immediately ? 'immediate' : 'at_period_end',
                    'completed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->recorded('cancellation_request.cancelled', $id, $before->id, $draft, [
                    'cancel_mode' => $immediately ? 'immediate' : 'at_period_end',
                ]);
            }

            return $after;
        });
    }

    public function offerFor(string $subscriptionId): ?SaveOfferTerms
    {
        $offer = $this->currentOffer($this->subscriptions->find($subscriptionId));

        return $offer === null ? null : $offer[1];
    }

    public function acceptOffer(string $subscriptionId, string $saveOfferId, CancellationDraft $draft): CancellationRequestView
    {
        $id = $this->database->connection()->transaction(function () use ($subscriptionId, $saveOfferId, $draft): string {
            $subscription = $this->subscriptions->lockAndFind($subscriptionId);

            return $this->takeOffer($subscription, $saveOfferId, $draft, null);
        });

        return $this->view($this->table()->where('id', $id)->first() ?? throw SaveOfferUnavailable::make());
    }

    public function openSession(
        string $subscriptionId,
        ?string $returnUrl,
        ?string $locale,
        ?string $requestKey,
        ?string $requestHash,
    ): IssuedCancellationSession {
        if ($requestKey !== null && ($existing = $this->table()->where('request_key', $requestKey)->first()) !== null) {
            if ($existing->request_hash !== $requestHash) {
                throw SessionKeyReused::make();
            }

            return new IssuedCancellationSession($this->view($existing), null);
        }

        $token = OpaqueToken::generate();
        $id = (string) Str::uuid();
        $now = Carbon::now();
        $expiresAt = $now->copy()->addMinutes((int) $this->config->get('ventpay.cancellation.session_minutes', 60));

        try {
            $this->database->connection()->transaction(function () use ($id, $token, $subscriptionId, $returnUrl, $locale, $requestKey, $requestHash, $now, $expiresAt): void {
                // Under the subscription's lock: two concurrent issues run one
                // after the other, so the second revokes the first and never
                // leaves two live addresses; the state is read where it holds.
                $subscription = $this->subscriptions->lockAndFind($subscriptionId);

                if ($subscription->cancelAtPeriodEnd || ! in_array($subscription->state, self::SESSION_STATES, true)) {
                    throw SubscriptionNotCancellable::make();
                }

                $offer = $this->currentOffer($subscription)[1] ?? null;

                // ADR 0007: one live address per subscription; a new one
                // withdraws the old (which then answers as unknown).
                $this->table()
                    ->where('subscription_id', $subscription->id)
                    ->where('channel', CancellationChannel::Hosted->value)
                    ->whereNull('outcome')
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);

                $this->table()->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'livemode' => $this->tenants->mode()->isLive(),
                    'subscription_id' => $subscription->id,
                    'plan_id' => $this->planOf($subscription),
                    'channel' => CancellationChannel::Hosted->value,
                    // The offer is fixed when the page is issued: the page
                    // shows this one, or none if it stops being available.
                    'save_offer_id' => $offer?->offerId,
                    'return_url' => $returnUrl,
                    'locale' => $locale,
                    'expires_at' => $expiresAt,
                    'request_key' => $requestKey,
                    'request_hash' => $requestHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->routes->register(self::KIND, $token, $id, $expiresAt);

                // No token, no address.
                $this->audit->record(
                    action: 'cancellation_session.created',
                    resourceType: 'cancellation_request',
                    resourceId: $id,
                    actor: $this->actors->actor(),
                    changes: [
                        'subscription_id' => $subscription->id,
                        'expires_at' => $expiresAt->toIso8601ZuluString(),
                        'offer_shown' => $offer !== null,
                    ],
                );
            });
        } catch (UniqueConstraintViolationException $race) {
            $existing = $requestKey === null ? null : $this->table()->where('request_key', $requestKey)->first();

            if ($existing === null) {
                throw $race;
            }

            return new IssuedCancellationSession($this->view($existing), null);
        }

        return new IssuedCancellationSession(
            $this->view($this->table()->where('id', $id)->first() ?? throw SubscriptionNotCancellable::make()),
            rtrim((string) $this->config->get('app.url'), '/').'/p/cancel/'.$token->value,
        );
    }

    public function page(string $token): ?CancellationPage
    {
        return $this->onSession($token, function (string $id): ?CancellationPage {
            $row = $this->table()->where('id', $id)->first();

            return $row === null || $row->revoked_at !== null ? null : $this->pageOf($row, $this->stateOf($row));
        });
    }

    public function submit(string $token, string $action, CancellationDraft $draft): ?CancellationPage
    {
        return $this->onSession($token, function (string $id) use ($action, $draft): ?CancellationPage {
            /** @var array{0: bool, 1: object|null} $result */
            $result = $this->database->connection()->transaction(function () use ($id, $action, $draft): array {
                $row = $this->table()->where('id', $id)->lockForUpdate()->first();

                if ($row === null || $row->revoked_at !== null || $this->stateOf($row) !== 'open') {
                    return [false, $row];
                }

                $subscription = $this->subscriptions->lockAndFind((string) $row->subscription_id);

                if ($action === 'accept_offer') {
                    $this->takeOffer($subscription, (string) ($row->save_offer_id ?? ''), $draft, (string) $row->id);
                } else {
                    $this->cancelOnPage($subscription, $row, $draft);
                }

                return [true, null];
            });

            if (! $result[0]) {
                // Answered before, expired, or withdrawn: nothing written.
                $row = $result[1];

                return $row === null || $row->revoked_at !== null ? null : $this->pageOf($row, $this->stateOf($row));
            }

            $row = $this->table()->where('id', $id)->first();

            // ADR 0009 5.: the confirmation e-mail is ventMail's; until it
            // lives, a log line — no address, no name, no words.
            Log::info('Cancellation flow completed; confirmation e-mail not sent.', [
                'cancellation_request' => $id,
                'outcome' => $row?->outcome,
            ]); // TODO: ventMail

            return $row === null ? null : $this->pageOf($row, 'done');
        });
    }

    /**
     * The hosted page's cancel: the lifecycle's boundary cancellation, unless
     * the subscription is already ending (cancelled elsewhere meanwhile) —
     * then the customer's answer is still recorded, and nothing else moves.
     */
    private function cancelOnPage(SubscriptionRef $subscription, object $row, CancellationDraft $draft): void
    {
        if (! $subscription->cancelAtPeriodEnd && ! $subscription->state->isTerminal()) {
            $this->subscriptions->cancel($subscription->id, false, self::LIFECYCLE_REASON['hosted']);
        }

        $now = Carbon::now();

        $this->table()->where('id', $row->id)->update([
            'reason_code' => $draft->reason?->value,
            'reason_ref' => $this->feedback($subscription->id, $draft),
            'outcome' => CancellationOutcome::Cancelled->value,
            'cancel_mode' => 'at_period_end',
            'completed_at' => $now,
            'updated_at' => $now,
        ]);

        $this->recorded('cancellation_request.cancelled', (string) $row->id, $subscription->id, $draft, [
            'cancel_mode' => 'at_period_end',
            'save_offer_id' => $row->save_offer_id,
        ]);
    }

    /**
     * Redeems the offer's coupon and records the acceptance — on the hosted
     * session's own row, or on a new one for /v1. Runs inside the caller's
     * transaction, with the subscription held.
     */
    private function takeOffer(SubscriptionRef $subscription, string $saveOfferId, CancellationDraft $draft, ?string $sessionId): string
    {
        $current = $this->currentOffer($subscription);

        if ($current === null || $current[1]->offerId !== $saveOfferId) {
            throw SaveOfferUnavailable::make();
        }

        [$terms, $offer] = $current;

        try {
            $this->coupons->redeem($terms->code, $subscription->id, $this->planOf($subscription), $subscription->currency);
        } catch (CouponNotApplicable) {
            throw SaveOfferUnavailable::make();
        }

        $now = Carbon::now();
        $columns = [
            'reason_code' => $draft->reason?->value,
            'reason_ref' => $this->feedback($subscription->id, $draft),
            'save_offer_id' => $offer->offerId,
            'outcome' => CancellationOutcome::OfferAccepted->value,
            'completed_at' => $now,
            'updated_at' => $now,
        ];

        $id = $sessionId ?? (string) Str::uuid();

        if ($sessionId !== null) {
            $this->table()->where('id', $sessionId)->update($columns);
        } else {
            $this->table()->insert($columns + [
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'livemode' => $this->tenants->mode()->isLive(),
                'subscription_id' => $subscription->id,
                'plan_id' => $this->planOf($subscription),
                'channel' => $draft->channel->value,
                'created_at' => $now,
            ]);
        }

        $this->recorded('cancellation_request.offer_accepted', $id, $subscription->id, $draft, ['save_offer_id' => $offer->offerId]);

        return $id;
    }

    /**
     * The tenant's active offer for this subscription's plan (a plan's own
     * before the tenant-wide one), if its coupon can be granted to it now —
     * and only once per subscription, never while it is ending or ended.
     *
     * @return array{0: CouponTerms, 1: SaveOfferTerms}|null
     */
    private function currentOffer(SubscriptionRef $subscription): ?array
    {
        if ($subscription->cancelAtPeriodEnd || $subscription->state->isTerminal()) {
            return null;
        }

        $accepted = $this->table()
            ->where('subscription_id', $subscription->id)
            ->where('outcome', CancellationOutcome::OfferAccepted->value)
            ->exists();

        if ($accepted) {
            return null;
        }

        $planId = $this->planOf($subscription);
        $offer = $this->database->connection()->table('save_offers')
            ->where('active', true)
            ->where(fn (Builder $query) => $query->where('plan_id', $planId)->orWhereNull('plan_id'))
            // The plan's own offer first; a null sorts last.
            ->orderByRaw('plan_id is null')
            ->first(['id', 'coupon_id']);

        if ($offer === null) {
            return null;
        }

        $terms = $this->coupons->redeemableFor((string) $offer->coupon_id, $planId, $subscription->currency);

        if ($terms === null) {
            return null;
        }

        foreach ($this->coupons->grantsFor($subscription->id) as $grant) {
            if ($grant->code === $terms->code) {
                return null;
            }
        }

        return [$terms, new SaveOfferTerms(
            offerId: (string) $offer->id,
            percentage: $terms->percentage,
            amount: $terms->amount,
            duration: $terms->duration,
            durationInPeriods: $terms->durationInPeriods,
        )];
    }

    /** The words, if any, to `reasons` — the id is the only thing kept beside the code. */
    private function feedback(string $subscriptionId, CancellationDraft $draft): ?string
    {
        $text = trim((string) $draft->text);

        if ($text === '') {
            return null;
        }

        return $this->reasons->store('subscription', $subscriptionId, 'subscription.cancellation_feedback', Str::limit($text, CancellationDraft::TEXT_LIMIT, ''));
    }

    /**
     * The audit entry: codes and ids. Neither the text nor its `reason_ref` —
     * the audit screen resolves a ref to its words, and the customer's words
     * are not an administrator's reading (ADR 0009).
     *
     * @param  array<string, mixed>  $extra
     */
    private function recorded(string $action, string $id, string $subscriptionId, CancellationDraft $draft, array $extra): void
    {
        $this->audit->record(
            action: $action,
            resourceType: 'cancellation_request',
            resourceId: $id,
            actor: $draft->channel === CancellationChannel::Hosted ? AuditActor::system() : $this->actors->actor(),
            changes: [
                'subscription_id' => $subscriptionId,
                'channel' => $draft->channel->value,
                'reason_code' => $draft->reason?->value,
                'feedback_given' => trim((string) $draft->text) !== '',
                ...$extra,
            ],
        );
    }

    private function pageOf(object $row, string $state): CancellationPage
    {
        $subscription = $this->subscriptions->find((string) $row->subscription_id);
        $offer = null;

        if ($state === 'open' && $row->save_offer_id !== null) {
            $current = $this->currentOffer($subscription);
            $offer = $current !== null && $current[1]->offerId === $row->save_offer_id ? $current[1] : null;
        }

        if ($state === 'done' && $row->outcome === CancellationOutcome::OfferAccepted->value) {
            $offer = $this->grantedOffer($subscription->id, (string) $row->save_offer_id);
        }

        return new CancellationPage(
            state: $state,
            serviceName: $this->tenant->name(),
            planName: $this->catalogue->plan($this->planOf($subscription))->name,
            subscriptionState: $subscription->state,
            accessUntil: $subscription->currentPeriodEnd->toDateTimeImmutable(),
            closingCharge: $this->closingCharge($subscription),
            timezone: $this->tenant->timezone(),
            offer: $offer,
            outcome: $row->outcome === null ? null : CancellationOutcome::from((string) $row->outcome),
            returnUrl: $row->return_url === null ? null : (string) $row->return_url,
            locale: $row->locale === null ? null : (string) $row->locale,
            livemode: (bool) $row->livemode,
        );
    }

    /**
     * Whether the current period still brings an invoice at its end — the
     * page must not promise "no further fees" when one will come. The same
     * questions the billing run asks (`DatabaseBillingRun::billAhead()`,
     * `opensOnUsagePrice()`), over the same facts, so the two cannot drift:
     *  - a trial is not billed (the run asks the state it served under);
     *  - any phase of the current period on a usage-based price: usage is
     *    only known — and billed — at the end, whatever the timing; the run
     *    decides by the phase that OPENED the period, and a usage phase
     *    anywhere in it can only make this answer more cautious, never less;
     *  - `arrears` (the default): the whole current period, at its end;
     *  - `advance`: nothing more once the run has raised this period's
     *    document (`advanceBilledPeriodStart` at the period start); until
     *    then — renewed at the boundary, the run not yet through — it still
     *    will.
     */
    private function closingCharge(SubscriptionRef $subscription): ClosingCharge
    {
        if ($subscription->state === SubscriptionState::Trialing) {
            return ClosingCharge::None;
        }

        // The version's derived price, if its phase carries one (HUMAN-QUEUE
        // #178 (e)): a model question, but an FX-derived phase has no price row
        // in the subscription's currency to ask the catalogue about.
        $pins = [];

        foreach ($this->subscriptions->phasesIn($subscription->id, $subscription->currentPeriodStart, $subscription->currentPeriodEnd) as $phase) {
            $pins[$phase->planVersionId] = $phase->fxPin;
        }

        foreach (array_unique([$subscription->planVersionId, ...array_keys($pins)]) as $versionId) {
            $usage = $this->prices->resolve(
                $versionId,
                $subscription->currency,
                $subscription->billingInterval,
                $subscription->intervalCount,
                null,
                $pins[$versionId] ?? null,
            )->price->definition->model->isUsageBased();

            if ($usage) {
                return ClosingCharge::Usage;
            }
        }

        if ($this->config->get('ventpay.billing.timing') !== 'advance') {
            return ClosingCharge::Period;
        }

        $billedAhead = $subscription->advanceBilledPeriodStart !== null
            && ! $subscription->advanceBilledPeriodStart->lessThan($subscription->currentPeriodStart);

        return $billedAhead ? ClosingCharge::None : ClosingCharge::Period;
    }

    /** What the customer took, for the confirmation: the grant just made. */
    private function grantedOffer(string $subscriptionId, string $offerId): ?SaveOfferTerms
    {
        $couponId = $this->database->connection()->table('save_offers')->where('id', $offerId)->value('coupon_id');
        $code = $couponId === null ? null : $this->coupons->codeOf((string) $couponId);
        // The save offer's own coupon, not whichever grant came last.
        $grants = array_values(array_filter($this->coupons->grantsFor($subscriptionId), fn ($g): bool => $code !== null && $g->code === $code));
        $grant = end($grants);

        return $grant === false ? null : new SaveOfferTerms(
            offerId: $offerId,
            percentage: $grant->terms->percentage,
            amount: $grant->terms->amount,
            duration: $grant->terms->duration,
            durationInPeriods: $grant->terms->durationInPeriods,
        );
    }

    private function stateOf(object $row): string
    {
        if ($row->outcome !== null) {
            return 'used';
        }

        return Carbon::parse((string) $row->expires_at)->isPast() ? 'expired' : 'open';
    }

    private function view(object $row): CancellationRequestView
    {
        return new CancellationRequestView(
            id: (string) $row->id,
            subscriptionId: (string) $row->subscription_id,
            channel: CancellationChannel::from((string) $row->channel),
            reason: $row->reason_code === null ? null : CancellationReason::from((string) $row->reason_code),
            outcome: $row->outcome === null ? null : CancellationOutcome::from((string) $row->outcome),
            saveOfferId: $row->save_offer_id === null ? null : (string) $row->save_offer_id,
            createdAt: Carbon::parse((string) $row->created_at)->toDateTimeImmutable(),
            completedAt: $row->completed_at === null ? null : Carbon::parse((string) $row->completed_at)->toDateTimeImmutable(),
            expiresAt: $row->expires_at === null ? null : Carbon::parse((string) $row->expires_at)->toDateTimeImmutable(),
        );
    }

    private function planOf(SubscriptionRef $subscription): string
    {
        return $this->catalogue->version($subscription->planVersionId)->planId;
    }

    /**
     * @template T
     *
     * @param  callable(string): T  $run
     * @return T|null
     */
    private function onSession(string $token, callable $run): mixed
    {
        $route = $this->routes->resolve(self::KIND, $token);

        if ($route === null) {
            return null;
        }

        return $this->tenants->runFor($route->tenantId, fn () => $run($route->resourceId), $route->mode);
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('cancellation_requests');
    }
}
