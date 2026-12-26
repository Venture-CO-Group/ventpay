<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Infrastructure\GatewayCredentialPolicy;
use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Stripe's rules for a key typed into the admin (ADR 0014 7.):
 * the world first (a live world needs PAYMENTS_LIVE; a live key never goes into
 * the test world), then the prefix, then one harmless read — `GET /v1/account`
 * with the CANDIDATE key — whose account id must be the recorded one, so a
 * mistyped or foreign key cannot stop a tenant's charges.
 */
final class StripeCredentialPolicy implements GatewayCredentialPolicy
{
    public function __construct(private readonly HttpFactory $http) {}

    public function check(Secret $candidate, Mode $world, string $externalAccountId): void
    {
        $key = $candidate->reveal();

        if ($world->isLive() && Config::get('ventpay.live.payments') !== true) {
            throw new CredentialRejected(CredentialRejected::LIVE_WORLD_DISABLED);
        }

        $mode = StripeKeyGuard::modeOf($key);

        if ($mode === null) {
            throw new CredentialRejected(CredentialRejected::INVALID_KEY);
        }

        if ($mode === 'live' && ! $world->isLive()) {
            throw new CredentialRejected(CredentialRejected::LIVE_KEY_IN_TEST_MODE);
        }

        if ($mode !== $world->value) {
            throw new CredentialRejected(CredentialRejected::WRONG_WORLD_KEY);
        }

        try {
            $response = $this->http->withToken($key)
                ->withHeaders(['Stripe-Version' => (string) Config::get('ventpay.payments.stripe.api_version')])
                ->timeout(10)
                ->get('https://api.stripe.com/v1/account');
        } catch (ConnectionException) {
            // Deliberately without the exception: nothing of the request travels onward.
            throw new CredentialRejected(CredentialRejected::PROVIDER_UNVERIFIABLE);
        } catch (Throwable) {
            throw new CredentialRejected(CredentialRejected::PROVIDER_UNVERIFIABLE);
        }

        if ($response->status() === 401) {
            throw new CredentialRejected(CredentialRejected::INVALID_KEY);
        }

        $id = $response->successful() ? $response->json('id') : null;

        if (! is_string($id) || preg_match('/^acct_[A-Za-z0-9_]+$/', $id) !== 1) {
            throw new CredentialRejected(CredentialRejected::PROVIDER_UNVERIFIABLE);
        }

        if (! hash_equals($externalAccountId, $id)) {
            throw new CredentialRejected(CredentialRejected::ACCOUNT_MISMATCH);
        }
    }
}
