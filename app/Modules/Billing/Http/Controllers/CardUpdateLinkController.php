<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Http\Support\SubscriptionAccess;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOrigin;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * `POST /v1/subscriptions/{id}/card-update-links` (M7.6, ADR 0007) —
 * additive: ventPay's hosted card update page for a subscription the
 * consumer app may reach (`SubscriptionAccess`). The answer carries the
 * address once; a retry under the same Idempotency-Key finds the same link
 * with `url` null. A new link revokes the subscription's live one. No
 * provider field.
 */
final class CardUpdateLinkController
{
    public function __construct(
        private readonly CardUpdateLinks $links,
        private readonly SubscriptionAccess $access,
        private readonly CurrentActor $actors,
        private readonly Repository $config,
    ) {}

    public function store(Request $request, string $subscription): JsonResponse
    {
        $ref = $this->access->visible($this->access->allowListFor($request), $subscription);

        /** @var list<string> $locales */
        $locales = $this->config->get('ventpay.locales.supported', ['en']);

        $validated = $request->validate([
            'locale' => ['sometimes', 'nullable', 'string', Rule::in($locales)],
        ]);

        $locale = $validated['locale'] ?? null;

        $issued = $this->links->issue(
            $ref->id,
            CardUpdateOrigin::Api,
            null,
            $locale,
            $this->requestKey($request),
            hash('sha256', (string) json_encode([$ref->id, $locale], JSON_THROW_ON_ERROR)),
        );

        return response()->json(['data' => [
            'id' => $issued->link->id,
            'subscription_id' => $issued->link->subscriptionId,
            'customer_id' => $issued->link->customerId,
            'status' => $issued->link->status,
            // Once: a retry under the same key answers null (ADR 0007).
            'url' => $issued->url,
            'expires_at' => Carbon::instance($issued->link->expiresAt)->toIso8601ZuluString(),
            'created_at' => Carbon::instance($issued->link->createdAt)->toIso8601ZuluString(),
        ]], 201);
    }

    /** The caller's key, bound to the caller: a retry finds the same link. */
    private function requestKey(Request $request): ?string
    {
        $key = $request->header('Idempotency-Key');

        if (! is_string($key) || $key === '') {
            return null;
        }

        $actor = $this->actors->actor();

        return hash('sha256', 'card-update-link|'.$actor->type.':'.($actor->id ?? '').'|'.$key);
    }
}
