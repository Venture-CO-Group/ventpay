<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Http\Support\SubscriptionAccess;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationChannel;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationDraft;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationReason;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationRequestView;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferDescription;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferTerms;
use App\Modules\Subscriptions\Domain\Contracts\CancellationFlow;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The cancellation flow through /v1 (M7.5, ADR 0009) — additive:
 *  - `POST …/cancellation-sessions`: ventPay's own hosted page for the
 *    customer the consumer app has already authenticated (ADR 0007 token);
 *  - `GET …/save-offer`: the one offer this subscription may be shown now, so
 *    an app with its own screen shows the same one, formatted here;
 *  - `POST …/save-offer/accept`: takes it.
 *
 * Which subscription a caller may reach is `SubscriptionAccess`'s answer, the
 * same as for every subscription endpoint. No provider field, no coupon code.
 */
final class CancellationController
{
    public function __construct(
        private readonly CancellationFlow $flow,
        private readonly SubscriptionAccess $access,
        private readonly TenantReturnOrigins $returnOrigins,
        private readonly CurrentActor $actors,
        private readonly Repository $config,
    ) {}

    public function session(Request $request, string $subscription): JsonResponse
    {
        $ref = $this->access->visible($this->access->allowListFor($request), $subscription);

        /** @var list<string> $locales */
        $locales = $this->config->get('ventpay.locales.supported', ['en']);

        $validated = $request->validate([
            'return_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url:https'],
            'locale' => ['sometimes', 'nullable', 'string', Rule::in($locales)],
        ]);

        $returnUrl = $validated['return_url'] ?? null;

        if ($returnUrl !== null && ! $this->returnOrigins->allows($returnUrl)) {
            throw ValidationException::withMessages(['return_url' => 'The address\'s origin is not on the tenant\'s allowed return origins.']);
        }

        $issued = $this->flow->openSession(
            $ref->id,
            $returnUrl,
            $validated['locale'] ?? null,
            $this->requestKey($request),
            hash('sha256', (string) json_encode([$ref->id, $returnUrl, $validated['locale'] ?? null], JSON_THROW_ON_ERROR)),
        );

        return response()->json(['data' => [
            'id' => $issued->session->id,
            'subscription_id' => $issued->session->subscriptionId,
            // Once: a retry under the same key answers null (ADR 0007).
            'url' => $issued->url,
            'expires_at' => $issued->session->expiresAt === null ? null : Carbon::instance($issued->session->expiresAt)->toIso8601ZuluString(),
        ]], 201);
    }

    public function offer(Request $request, string $subscription): JsonResponse
    {
        $ref = $this->access->visible($this->access->allowListFor($request), $subscription);
        $offer = $this->flow->offerFor($ref->id);

        return response()->json(['data' => [
            'subscription_id' => $ref->id,
            'available' => $offer !== null,
            'offer' => $offer === null ? null : $this->offerShape($offer, MoneyDisplay::requestLocale()),
        ]]);
    }

    public function accept(Request $request, string $subscription): JsonResponse
    {
        $ref = $this->access->visible($this->access->allowListFor($request), $subscription);

        $validated = $request->validate([
            'save_offer_id' => ['required', 'string', 'uuid'],
            'reason_code' => ['sometimes', 'nullable', Rule::enum(CancellationReason::class)],
            'reason_text' => ['sometimes', 'nullable', 'string', 'max:'.CancellationDraft::TEXT_LIMIT],
        ]);

        $accepted = $this->flow->acceptOffer($ref->id, $validated['save_offer_id'], new CancellationDraft(
            CancellationChannel::Api,
            isset($validated['reason_code']) ? CancellationReason::from($validated['reason_code']) : null,
            $validated['reason_text'] ?? null,
        ));

        return response()->json(['data' => $this->requestShape($accepted)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function offerShape(SaveOfferTerms $offer, string $locale): array
    {
        return [
            'id' => $offer->offerId,
            'kind' => 'discount',
            'percent_off' => $offer->percentage?->formatted(),
            'amount_off' => $offer->amount === null ? null : [
                'amount_minor' => $offer->amount->amountMinor,
                'currency' => $offer->amount->currency->code,
                'display' => MoneyDisplay::format($offer->amount, $locale),
            ],
            'duration' => $offer->duration->value,
            'duration_in_periods' => $offer->durationInPeriods,
            'description' => SaveOfferDescription::of($offer, $locale),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requestShape(CancellationRequestView $view): array
    {
        return [
            'id' => $view->id,
            'subscription_id' => $view->subscriptionId,
            'channel' => $view->channel->value,
            'reason_code' => $view->reason?->value,
            'outcome' => $view->outcome?->value,
            'save_offer_id' => $view->saveOfferId,
            'created_at' => Carbon::instance($view->createdAt)->toIso8601ZuluString(),
            'completed_at' => $view->completedAt === null ? null : Carbon::instance($view->completedAt)->toIso8601ZuluString(),
        ];
    }

    /** The caller's key, bound to the caller: a retry finds the same session. */
    private function requestKey(Request $request): ?string
    {
        $key = $request->header('Idempotency-Key');

        if (! is_string($key) || $key === '') {
            return null;
        }

        $actor = $this->actors->actor();

        return hash('sha256', 'cancellation-session|'.$actor->type.':'.($actor->id ?? '').'|'.$key);
    }
}
