<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\ServiceTokenVerifier;
use App\Modules\Identity\Domain\CredentialStatus;
use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * The service-token seam until ventSSO is wired in.
 *
 * TODO ventSSO (M0.2 follow-up): replace with client_credentials introspection
 * against the issuer's JWKS. This implementation verifies no signature, so it
 * refuses to run whenever an issuer is configured or the environment is
 * production — a development stand-in must never be mistaken for the real one.
 */
final class DevServiceTokenVerifier implements ServiceTokenVerifier
{
    private const PREFIX = 'dev.';

    public function __construct(
        private readonly Application $app,
        private readonly TenantContext $tenants,
    ) {}

    public function verify(string $token): ServiceIdentity
    {
        $this->refuseOutsideDevelopment();

        $claims = $this->decode($token);

        $audience = (string) Config::get('ventpay.identity.audience');

        if (($claims['aud'] ?? null) !== $audience) {
            throw InvalidServiceToken::because('audience is not '.$audience);
        }

        $clientId = $claims['azp'] ?? null;

        if (! is_string($clientId) || $clientId === '') {
            throw InvalidServiceToken::because('no client');
        }

        $tenantId = $claims['tenant_id'] ?? null;

        if (! is_string($tenantId) || ! Str::isUuid($tenantId)) {
            throw InvalidServiceToken::because('no usable tenant');
        }

        // service_clients says which world each client is for and is not
        // filtered by it, so either mode finds the row; test, because that is
        // the world that always exists.
        $client = $this->tenants->runFor(
            $tenantId,
            fn (): ?ServiceClient => ServiceClient::query()->where('client_id', $clientId)->first(),
            Mode::Test,
        );

        if ($client === null) {
            throw InvalidServiceToken::because('unknown client');
        }

        if ($client->isRevoked()) {
            throw InvalidServiceToken::because('client is revoked');
        }

        if ($client->credential_status !== CredentialStatus::Active->value) {
            // A `pending_ventsso` client has a permission row and no live
            // credential yet — `attestCredential()` is the owner's word that
            // one now exists (SHOULD #3, wizard packet 1 review). Accepting
            // a token for it anyway would let a half-wired integration (or a
            // dev token forged against a client id that was only ever
            // registered, never attested) authenticate as though it were
            // live.
            throw InvalidServiceToken::because('client credential is not active');
        }

        return new ServiceIdentity(
            clientId: $client->client_id,
            tenantId: $tenantId,
            scopes: $this->grantedScopes($claims['scope'] ?? '', $client->scopes ?? []),
            livemode: (bool) $client->livemode,
        );
    }

    /**
     * The token may ask for anything; the client's own set is the ceiling.
     *
     * @param  list<string>  $granted
     * @return list<string>
     */
    private function grantedScopes(mixed $requested, array $granted): array
    {
        if (! is_string($requested) || trim($requested) === '') {
            return $granted;
        }

        $asked = preg_split('/\s+/', trim($requested)) ?: [];

        return array_values(array_intersect($granted, $asked));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $token): array
    {
        if (! str_starts_with($token, self::PREFIX)) {
            throw InvalidServiceToken::because('unrecognised format');
        }

        $payload = base64_decode(substr($token, strlen(self::PREFIX)), true);

        if ($payload === false) {
            throw InvalidServiceToken::because('payload is not base64');
        }

        $claims = json_decode($payload, true);

        if (! is_array($claims)) {
            throw InvalidServiceToken::because('payload is not a JSON object');
        }

        /** @var array<string, mixed> $claims */
        return $claims;
    }

    /**
     * Allow-by-default was the mistake here: refusing only in production and
     * only with an issuer set meant APP_ENV=prod, APP_ENV=staging or an env
     * file that never copied VENTSSO_ISSUER all left a signature-free
     * verifier running — one that takes the tenant from an unsigned claim.
     * It now takes a known-safe environment *and* a deliberate switch.
     */
    private function refuseOutsideDevelopment(): void
    {
        $issuer = Config::get('ventpay.family.ventsso_issuer');

        $allowed = $this->app->environment(['local', 'testing'])
            && Config::get('ventpay.identity.dev_tokens') === true
            && (! is_string($issuer) || $issuer === '');

        if (! $allowed) {
            throw InvalidServiceToken::because(
                'the development verifier needs a local or testing environment and '
                .'VENTPAY_DEV_TOKENS=true, and no configured issuer — TODO ventSSO'
            );
        }
    }
}
