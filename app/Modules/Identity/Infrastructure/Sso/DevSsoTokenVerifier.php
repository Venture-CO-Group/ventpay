<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\SsoTokenVerifier;
use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\RoleMapper;
use App\Modules\Identity\Domain\SsoIdentity;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;

/**
 * The ID-token seam until ventSSO is wired in.
 *
 * TODO ventSSO (M0.2 follow-up): verify RS256 against the issuer's JWKS, check
 * iss, aud, exp, iat and nonce. Signature verification needs a JWT library,
 * which is a dependency decision for the owner — see PHASE.md. Until then this
 * refuses to run with a configured issuer or in production.
 */
final class DevSsoTokenVerifier implements SsoTokenVerifier
{
    private const PREFIX = 'dev.';

    public function __construct(
        private readonly Application $app,
        private readonly RoleMapper $roles,
    ) {}

    public function verify(string $idToken): SsoIdentity
    {
        $issuer = Config::get('ventpay.family.ventsso_issuer');

        if ($this->app->environment('production') || (is_string($issuer) && $issuer !== '')) {
            throw InvalidSsoToken::because(
                'the development verifier cannot be used with a configured issuer — TODO ventSSO'
            );
        }

        if (! str_starts_with($idToken, self::PREFIX)) {
            throw InvalidSsoToken::because('unrecognised format');
        }

        $payload = base64_decode(substr($idToken, strlen(self::PREFIX)), true);

        if ($payload === false) {
            throw InvalidSsoToken::because('payload is not base64');
        }

        $claims = json_decode($payload, true);

        if (! is_array($claims)) {
            throw InvalidSsoToken::because('payload is not a JSON object');
        }

        $subject = $claims['sub'] ?? null;

        if (! is_string($subject) || $subject === '') {
            throw InvalidSsoToken::because('no subject');
        }

        /** @var array<string, mixed> $claims */
        return new SsoIdentity(
            subject: $subject,
            email: is_string($claims['email'] ?? null) ? $claims['email'] : null,
            name: is_string($claims['name'] ?? null) ? $claims['name'] : null,
            roles: $this->roles->map($claims),
        );
    }
}
