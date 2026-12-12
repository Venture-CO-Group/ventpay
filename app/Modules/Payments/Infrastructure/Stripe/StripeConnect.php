<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Gateway\AccountSessionResult;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUnreachable;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUpdate;
use App\Modules\Payments\Domain\Gateway\EmbeddedComponentSources;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Merchant\LegalForm;
use App\Modules\Payments\Domain\Merchant\OnboardingComponent;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use RuntimeException;

/**
 * Connect V3a (ADR 0012 3.–4.): merchants' own Stripe accounts and the
 * short-lived Account Session the embedded components run on.
 *
 * The account configuration is the owner's decision (#147), and it is not
 * a parameter: requirement collection and negative balances are Stripe's, the
 * merchant pays Stripe's fees, and the merchant gets the full Dashboard. None
 * of it can be changed on an existing account, which is why a caller cannot
 * pass it.
 *
 * Platform-level calls (no `Stripe-Account` header): the account itself and
 * its session are objects of the platform. Charging ON the account comes with
 * V4.
 */
final class StripeConnect
{
    public function __construct(
        private readonly StripeClient $client,
        private readonly StripeErrorMapper $errors,
        private readonly StripeAccountStateMapper $states,
        private readonly TenantContext $tenants,
    ) {}

    /**
     * Connect.js's own requirements of the page that hosts it — Stripe's
     * "CSP and HTTP header requirements" for Connect embedded components
     * (docs.stripe.com/connect/get-started-connect-embedded-components,
     * read 2026-12-12): script and frames from connect-js.stripe.com and
     * js.stripe.com, images from *.stripe.com, and the hash of the empty style
     * element it inserts. The loader is the unversioned-by-us v1.0 address the
     * official `@stripe/connect-js` package injects; never self-hosted.
     */
    public static function embeddedComponentSources(): EmbeddedComponentSources
    {
        return new EmbeddedComponentSources(
            loaderUrl: 'https://connect-js.stripe.com/v1.0/connect.js',
            scripts: ['https://connect-js.stripe.com', 'https://js.stripe.com'],
            frames: ['https://connect-js.stripe.com', 'https://js.stripe.com'],
            images: ['https://*.stripe.com'],
            styleHashes: ['sha256-0hAheEzaMe6uXIKV4EehS9pu1am1lj/KnnzrOYqckXk='],
        );
    }

    public function create(ConnectedAccountRequest $request): ConnectedAccountState
    {
        $payload = [
            'country' => strtoupper($request->country),
            'email' => $request->email,
            'default_currency' => strtolower($request->currency),
            'business_type' => match ($request->legalForm) {
                // An egyéni vállalkozó is a natural person to Stripe: the
                // `company.structure` values for sole proprietors are not
                // offered for every country, `individual` is (V3a; to be
                // confirmed in the sandbox with #148).
                LegalForm::Individual, LegalForm::SoleProprietor => 'individual',
                LegalForm::Company => 'company',
                LegalForm::NonProfit => 'non_profit',
            },
            'business_profile' => array_filter([
                'name' => $request->displayName,
                'url' => $request->url,
                'mcc' => StripeMerchantCategory::mcc($request->businessCategory),
                // The same contact fields a later update writes, so the /v1
                // `email`/`phone` mean one Stripe field each, from the start.
                'support_email' => $request->email,
                'support_phone' => $request->phone,
            ], fn (?string $value): bool => $value !== null && $value !== ''),
            'controller' => [
                'requirement_collection' => 'stripe',
                'losses' => ['payments' => 'stripe'],
                'fees' => ['payer' => 'account'],
                'stripe_dashboard' => ['type' => 'full'],
            ],
            'capabilities' => ['card_payments' => ['requested' => 'true']],
            // A label for whoever reads the Dashboard. Never a lookup key: the
            // account is found by its own id (ADR 0012 14.).
            'metadata' => ['ventpay_merchant' => $request->merchantId],
        ];

        $address = $this->address($request->registeredAddress);

        if ($payload['business_type'] === 'individual') {
            $payload['individual'] = array_filter([
                'first_name' => $this->field($request->representative, 'first_name'),
                'last_name' => $this->field($request->representative, 'last_name'),
                'email' => $this->field($request->representative, 'email'),
                'phone' => $this->field($request->representative, 'phone'),
                'address' => $address,
            ], fn (mixed $value): bool => $value !== null && $value !== []);
        } else {
            // A company's representative is NOT prefilled: Stripe collects the
            // persons in its own onboarding, and data minimisation says what
            // Stripe will ask the merchant for is not sent twice (ADR 0012 4.).
            $payload['company'] = array_filter([
                'name' => $request->legalName,
                'tax_id' => $request->taxNumber,
                'vat_id' => $request->euVatNumber,
                'phone' => $request->phone,
                'address' => $address,
            ], fn (mixed $value): bool => $value !== null && $value !== []);
        }

        $body = $this->client->post('accounts', $payload, 'connect.account.create', $request->idempotencyKey);

        return $this->states->state($this->answered($body, 'create a connected account'));
    }

    public function update(ConnectedAccountUpdate $update): ConnectedAccountState
    {
        $this->assertAccount($update->accountReference);

        // `email` goes to the support address, not the account's login email:
        // on a full-Dashboard account that one is the merchant's own Stripe
        // identity, and the merchant changes it there (ADR 0012 4.).
        $profile = array_filter([
            'name' => $update->displayName,
            'support_email' => $update->email,
            'support_phone' => $update->phone,
            'url' => $update->url,
        ], fn (?string $value): bool => $value !== null);

        if ($update->clearUrl) {
            // An empty string is how the v1 API unsets a field.
            $profile['url'] = '';
        }

        $body = $this->client->post(
            "accounts/{$update->accountReference}",
            $profile === [] ? [] : ['business_profile' => $profile],
            'connect.account.update',
            $update->idempotencyKey,
        );

        return $this->states->state($this->answered($body, 'update a connected account'));
    }

    public function retrieve(string $reference): ConnectedAccountState
    {
        $this->assertAccount($reference);

        $body = $this->client->get("accounts/{$reference}", []);
        $error = is_array($body['error'] ?? null) ? $body['error'] : null;

        // The platform may no longer see the account: what a read returns
        // once the merchant disconnected it (ADR 0012 3.4). Only the
        // provider's own word counts (security review B1): a `permission_error`,
        // or an `invalid_request_error` whose code is `account_invalid`.
        // Anything else — the client's own `unreadable_response` for a
        // non-JSON 4xx from a proxy, `parameter_unknown`, `resource_missing`,
        // a bad API version, the platform key's `authentication_error` — is a
        // failed call, never a disconnection. The exact shape is the
        // documentation's until #150 lets the sandbox show it.
        if ($error !== null && $this->saysUnreachable($error)) {
            throw ConnectedAccountUnreachable::make();
        }

        return $this->states->state($this->answered($body, 'read a connected account'));
    }

    public function session(AccountSessionRequest $request): AccountSessionResult
    {
        $this->assertAccount($request->accountReference);

        // Before the provider is asked: a session opened with no usable key
        // behind it is a session the merchant can never load.
        $publicKey = $this->publishableKey();

        $components = [];

        foreach ($request->components as $component) {
            $components[match ($component) {
                OnboardingComponent::Onboarding => 'account_onboarding',
                OnboardingComponent::Management => 'account_management',
                OnboardingComponent::Notifications => 'notification_banner',
            }] = [
                'enabled' => 'true',
                // ADR 0012 14. (c), decided here rather than left to Stripe's
                // defaults: the merchant adds and changes the payout bank
                // account in the component, and Stripe authenticates the user
                // for it. With `requirement_collection=stripe` (#147) Stripe
                // collects the bank account and the platform may not switch
                // either off; a bearer session secret alone therefore never
                // changes where the merchant's money goes — Stripe's own
                // user authentication stands in front of it.
                'features' => [
                    'external_account_collection' => 'true',
                    'disable_stripe_user_authentication' => 'false',
                ],
            ];
        }

        $body = $this->answered($this->client->post(
            'account_sessions',
            ['account' => $request->accountReference, 'components' => $components],
            'connect.account_session',
            $request->idempotencyKey,
        ), 'open an account session');

        $secret = $body['client_secret'] ?? null;
        $expires = $body['expires_at'] ?? null;

        if (! is_string($secret) || $secret === '' || ! is_int($expires)) {
            throw GatewayCallFailed::unanswered('the account session');
        }

        return new AccountSessionResult(
            // Which loader the SDK runs; the provider's name stays in the
            // opaque bootstrap blob, not in a public field (ADR 0012 5.).
            component: 'stripe-connect',
            secret: $secret,
            publicKey: $publicKey,
            expiresAt: Carbon::createFromTimestamp($expires),
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function answered(array $body, string $operation): array
    {
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw GatewayCallFailed::because($operation, $failure);
        }

        if (! isset($body['id']) && ! isset($body['client_secret'])) {
            throw GatewayCallFailed::because($operation, GatewayFailure::TemporarilyUnavailable);
        }

        return $body;
    }

    /**
     * The reference goes into a URL path: anything but an account id is
     * refused before a request is built.
     */
    private function assertAccount(string $reference): void
    {
        if (preg_match('/^acct_[A-Za-z0-9]{1,64}\z/', $reference) !== 1) {
            throw new InvalidArgumentException('Not a connected-account reference.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $address
     * @return array<string, string>|null
     */
    private function address(?array $address): ?array
    {
        if ($address === null) {
            return null;
        }

        $fields = array_filter([
            'line1' => $this->field($address, 'line1'),
            'line2' => $this->field($address, 'line2'),
            'city' => $this->field($address, 'city'),
            'postal_code' => $this->field($address, 'postal_code'),
            'country' => ($country = $this->field($address, 'country')) !== null ? strtoupper($country) : null,
        ], fn (?string $value): bool => $value !== null && $value !== '');

        return $fields === [] ? null : $fields;
    }

    /**
     * @param  array<string, mixed>|null  $values
     */
    private function field(?array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The world's publishable key, held to the world like the secret is
     * (StripeKeyGuard): a test key in the live world would load the embedded
     * onboarding against the sandbox, and the merchant would onboard nowhere.
     */
    private function publishableKey(): string
    {
        $live = $this->tenants->mode()->isLive();
        $name = $live ? 'STRIPE_LIVE_PUBLISHABLE_KEY' : 'STRIPE_PUBLISHABLE_KEY';
        $key = Config::get($live ? 'ventpay.payments.stripe.live_publishable_key' : 'ventpay.payments.stripe.publishable_key');

        // A configuration fault, not the caller's: a RuntimeException (500),
        // never a 400 that tells the tenant to change its request.
        if (! is_string($key) || $key === '') {
            throw new RuntimeException("{$name} is not configured; the embedded onboarding cannot load without it.");
        }

        if (! str_starts_with($key, $live ? 'pk_live_' : 'pk_test_')) {
            throw new RuntimeException("{$name} does not belong to this world.");
        }

        return $key;
    }

    /**
     * @param  array<array-key, mixed>  $error
     */
    private function saysUnreachable(array $error): bool
    {
        $type = $error['type'] ?? null;

        return $type === 'permission_error'
            || ($type === 'invalid_request_error' && ($error['code'] ?? null) === 'account_invalid');
    }
}
