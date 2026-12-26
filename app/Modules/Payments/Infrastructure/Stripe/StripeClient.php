<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Infrastructure\GatewayAccounts;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Config;

/**
 * The HTTP half of the Stripe adapter.
 *
 * Hand-written rather than the official SDK, deliberately: a contract test
 * forbids the provider SDK's root namespace anywhere in `app/`, because an
 * SDK's types spread past the adapter the moment somebody returns one, and
 * then a second provider is a project. What we need of the API is six
 * form-encoded POSTs.
 *
 * The secret never leaves this class, and never reaches a log: Laravel's HTTP
 * client records request headers in its exception messages, so failures are
 * raised from the decoded body rather than by `throw()`.
 */
final class StripeClient
{
    private const BASE = 'https://api.stripe.com/v1/';

    /**
     * Our own code for "the provider did not tell us what happened".
     *
     * Distinct from every provider code on purpose: a 429 that arrives as
     * Stripe's JSON is Stripe refusing the request — nothing was charged. A
     * 429 that arrives as an edge's HTML is a request whose outcome we never
     * learned, and the charge may well have gone through. The two look alike
     * from the status line and are opposite in what they cost.
     */
    public const UNREADABLE = 'unreadable_response';

    /**
     * Client errors that are not the client's fault.
     *
     * A 408 is a timeout and a 429 is throttling; neither is avoided by
     * sending something different, so neither is final. One list, because two
     * definitions of one rule is one too many — and both ways out of this
     * class have to read them the same.
     *
     * @var list<int>
     */
    private const TRANSIENT_CLIENT_ERRORS = [408, 429];

    public function __construct(
        private readonly HttpFactory $http,
        private readonly TenantContext $tenants,
        private readonly GatewayAccounts $accounts,
        private readonly StripeCredentials $credentials,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload, string $endpoint, string $idempotencyKey, ?string $onAccount = null): array
    {
        try {
            return $this->send($path, $payload, $endpoint, $idempotencyKey, $onAccount);
        } catch (ConnectionException) {
            // No answer at all: a timeout, a reset connection, a DNS failure.
            // The commonest "we do not know" of the lot, and the one most
            // likely to have charged the customer — the request left.
            //
            // Raised, it escapes the whole payment flow: no state, no event,
            // a document locked by a payment nobody will ever look at again.
            // Turned into the same unreadable-response shape, every caller's
            // existing handling covers it.
            return $this->unreadable(transient: true);
        }
    }

    /**
     * The checks `post()` makes before a request leaves, on their own: a
     * caller that must tell "never sent" from "sent, answer unknown" runs
     * them first (Connect V4b review). `post()` still makes them.
     */
    public function assertSendable(?string $onAccount = null): void
    {
        $this->accounts->assertUsable('stripe', $this->mode() === 'live');
        $this->onAccount($onAccount);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function send(string $path, array $payload, string $endpoint, string $idempotencyKey, ?string $onAccount): array
    {
        // Before the request leaves, in the one place every request passes
        // through. A live charge made with a test key fails harmlessly; a test
        // charge made with a live key takes real money from a real customer,
        // and no reconciliation gives it back without a refund and an apology.
        //
        // The check also requires the tenant's account to be on record at all.
        // That is deliberate: charging through an account nobody wrote down is
        // how the reconciliation in M2.4 finds money it cannot attribute.
        // The key is resolved ONCE per call (a stored key is a database read and a KMS open): the world check
        // runs inside, on every call (ADR 0004 §9), and the same value goes out.
        $secret = $this->secret();
        $this->accounts->assertUsable('stripe', $this->world()->isLive());

        $response = $this->http
            ->withToken($secret)
            ->withHeaders($this->onAccount($onAccount) + [
                'Idempotency-Key' => $this->scopedKey($endpoint, $idempotencyKey),
                // Pinned: Stripe changes response shapes between versions, and
                // "whatever the account is set to" means a dashboard click can
                // change what this adapter parses.
                'Stripe-Version' => (string) Config::get('ventpay.payments.stripe.api_version'),
            ])
            ->asForm()
            ->post(self::BASE.ltrim($path, '/'), $payload);

        $body = $response->json();

        if (is_array($body)) {
            /** @var array<string, mixed> $body */
            return $body;
        }

        // A response we cannot read at all: an edge 502 in HTML, a truncated
        // body, a proxy's error page. The provider's own error shapes map to
        // TemporarilyUnavailable through `error.type`, but those arrive as
        // JSON — this path does not, and it used to become "no id in the
        // response", an exception. Dunning reads a GatewayFailure and cannot
        // read an exception: the job retried for ever, or the renewal was
        // lost.
        //
        // Synthesised in the provider's own vocabulary rather than returned as
        // a special case, so every caller's existing error handling covers it.
        // Only a 4xx says the request was ours to fix — and not every 4xx;
        // see TRANSIENT_CLIENT_ERRORS. Read as final those are renewals
        // dunning never collects.
        return $this->unreadable(
            transient: $this->isTransient($response->status(), $response->clientError()),
        );
    }

    /**
     * The shape used for every answer we could not read, however it failed.
     *
     * @return array<string, mixed>
     */
    private function unreadable(bool $transient): array
    {
        return ['error' => [
            'type' => $transient ? 'api_error' : 'invalid_request_error',
            // The one code this adapter invents, and it means exactly one
            // thing: we did not learn what happened. Everything else in the
            // error table is the provider's own word for something it decided.
            'code' => self::UNREADABLE,
        ]];
    }

    /**
     * The account gate on its own, for a caller that will not make a call.
     *
     * The reconciliation reuses one fetch of the provider's ledger across
     * every tenant; the tenants after the first never reach post() or get(),
     * and so never reach the check below. A rule with a second way out of the
     * building is not a rule — this is how the other exit passes it too.
     */
    public function assertAccountUsable(): void
    {
        $this->accounts->assertUsable('stripe', $this->mode() === 'live');
    }

    /**
     * Nested values allowed, because the provider's list filters are nested:
     * `created[gte]`, `expand[]`. Laravel's client serialises them in the
     * bracket form the provider expects.
     *
     * @param  array<string, string|int|array<string|int, string|int>>  $query
     * @param  array{timeout: int, connect: int}|null  $timeouts  seconds; null keeps the client default
     * @return array<string, mixed>
     */
    public function get(string $path, array $query, ?string $onAccount = null, ?array $timeouts = null): array
    {
        // The same gate as a write. A read does not move money, but "we do not
        // call a provider account nobody wrote down" stops being a rule the
        // moment there is a second way out of the building — and the next
        // caller inherits the hole, not the rule.
        $secret = $this->secret();
        $this->accounts->assertUsable('stripe', $this->world()->isLive());

        try {
            $request = $this->http
                ->withToken($secret)
                ->withHeaders($this->onAccount($onAccount) + ['Stripe-Version' => (string) Config::get('ventpay.payments.stripe.api_version')]);

            // A screen's read, not a money-moving call: a caller may ask for
            // a shorter leash. The default stays the shared one.
            if ($timeouts !== null) {
                $request = $request->timeout($timeouts['timeout'])->connectTimeout($timeouts['connect']);
            }

            $response = $request->get(self::BASE.ltrim($path, '/'), $query);

            $body = $response->json();

            if (is_array($body)) {
                /** @var array<string, mixed> $body */
                return $body;
            }

            return $this->unreadable(
                // The same reading as the write path: a 408 is a timeout and a
                // 429 is throttling, neither of which a different request
                // would avoid.
                transient: $this->isTransient($response->status(), $response->clientError()),
            );
        } catch (ConnectionException) {
            return $this->unreadable(transient: true);
        }
    }

    /**
     * A call made AS a connected account (direct charges, ADR 0012 2.): the
     * platform's key with the `Stripe-Account` header. Only an account id is
     * ever put in a header.
     *
     * @return array<string, string>
     */
    private function onAccount(?string $account): array
    {
        if ($account === null) {
            return [];
        }

        if (preg_match('/^acct_[A-Za-z0-9]{1,64}\z/', $account) !== 1) {
            throw new \InvalidArgumentException('Not a connected-account reference.');
        }

        return ['Stripe-Account' => $account];
    }

    private function isTransient(int $status, bool $clientError): bool
    {
        return ! $clientError || in_array($status, self::TRANSIENT_CLIENT_ERRORS, true);
    }

    /**
     * The key actually sent, which is not the key the caller passed.
     *
     * An idempotency key is unique within a tenant — the store's index is
     * `(tenant_id, idempotency_key, endpoint)` — so two tenants may
     * legitimately use the same one. Sent as-is, the second tenant's charge
     * would come back as the first tenant's result: the same amount, the same
     * reference, and a payment recorded against a customer who never made it.
     *
     * The endpoint is in the digest for the same reason it is in the internal
     * unique index — `(tenant_id, idempotency_key, endpoint)`. A caller may
     * legitimately use one key for the charge and the refund of one invoice;
     * sent identically the provider answers the second with an idempotency
     * error, which maps to a non-retryable refusal, and the refund silently
     * never happens.
     *
     * Hashed rather than concatenated, because Stripe caps the key at 255
     * characters and a tenant id plus a caller's key has no such bound.
     */
    private function scopedKey(string $endpoint, string $idempotencyKey): string
    {
        return 'ventpay_'.hash('sha256', $this->tenants->id().':'.$endpoint.':'.$idempotencyKey);
    }

    /**
     * Which mode the configured key is for.
     *
     * The prefixes are Stripe's, so reading them belongs here and not in the
     * factory — a second provider spells this differently or not at all.
     *
     * Both key types: `sk_` is a full secret key and `rk_` a restricted one,
     * and a restricted key is what least privilege actually recommends for a
     * payment integration. Reading only `sk_live_` made an `rk_live_` key
     * look like a test key, so a tenant recorded against a test account would
     * have charged a *live* one — the exact event this check exists to stop.
     * The repository's own secret scanner already knows the pair
     * (`(sk|rk|pk)_live_`); two definitions of "a live key" in one repository
     * is one too many.
     *
     * An unrecognised shape is refused rather than assumed to be a test key.
     * A truncated value, a mistyped environment variable or another provider's
     * key all fail the `sk_live_` test, and reading them as "test" is a
     * default that opens outward.
     */
    private function mode(): string
    {
        // The key is the bound world's, and its prefix is checked against
        // that world on every call (ADR 0004 §9) — not only at boot.
        $this->credentials->secretFor($this->world());

        return $this->world()->value;
    }

    /**
     * The card-replacement page's configuration for the bound world, and the
     * environment key it comes from (HUMAN-QUEUE #119). A configuration
     * belongs to one Stripe mode, so each world has its own — the test one
     * never stands in for the live one (deploy/stripe-portal-configuration.sh).
     *
     * @return array{string, string} the configuration id (maybe empty), its key
     */
    public function portalConfiguration(): array
    {
        return $this->world()->isLive()
            ? [(string) Config::get('ventpay.payments.stripe.live_portal_configuration', ''), 'STRIPE_LIVE_PORTAL_CONFIGURATION']
            : [(string) Config::get('ventpay.payments.stripe.portal_configuration', ''), 'STRIPE_PORTAL_CONFIGURATION'];
    }

    private function secret(): string
    {
        return $this->credentials->secretFor($this->world());
    }

    /**
     * The world this call is for: the bound one, or test with nothing bound
     * (a deployment-level read such as the account check of a fresh tenant).
     */
    private function world(): Mode
    {
        return $this->tenants->has() ? $this->tenants->mode() : Mode::Test;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function failureIn(array $body, StripeErrorMapper $errors): ?GatewayFailure
    {
        if (! isset($body['error']) || ! is_array($body['error'])) {
            return null;
        }

        $error = $body['error'];

        return $errors->map(
            is_string($error['type'] ?? null) ? $error['type'] : null,
            is_string($error['code'] ?? null) ? $error['code'] : null,
            is_string($error['decline_code'] ?? null) ? $error['decline_code'] : null,
        );
    }
}
