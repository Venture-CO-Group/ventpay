<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\CredentialStatus;
use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Identity\Domain\PrefixRole;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;

/**
 * From "a token named this client in this tenant" to what the client may do
 * here — the half of service-token verification that is ventPay's own, shared
 * by the development verifier and the ventSSO one so the two cannot drift.
 *
 * Asked on EVERY request, not cached for the token's lifetime: a revoked
 * client (an offboarded tenant revokes all of its own) must stop at the next
 * request, not when its last token expires (HUMAN-QUEUE #80 (c)).
 */
final readonly class ServiceClientLookup
{
    public function __construct(private TenantContext $tenants) {}

    /**
     * @param  list<string>|null  $requested  the scopes the token asks for; null
     *                                        means it named none at all (the
     *                                        development token's legacy reading:
     *                                        the client's whole set)
     *
     * @throws InvalidServiceToken
     */
    public function identityFor(string $tenantId, string $clientId, ?array $requested): ServiceIdentity
    {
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
            // a token for it anyway would let a half-wired integration
            // authenticate as though it were live.
            throw InvalidServiceToken::because('client credential is not active');
        }

        // A reader's ceiling is read scopes only, applied here on every
        // request as well (2026-12-26): registration and a CHECK constraint
        // already refuse a write scope on a reader's row, and this keeps one
        // that got there any other way from ever reaching `RequireScope`.
        $granted = PrefixRole::from($client->prefix_role)->ceiling($client->scopes ?? []);

        return new ServiceIdentity(
            clientId: $client->client_id,
            tenantId: $tenantId,
            // The token may ask for anything; the client's own set is the ceiling.
            scopes: $requested === null ? $granted : array_values(array_intersect($granted, $requested)),
            livemode: (bool) $client->livemode,
            tokenProduct: $client->consumes_product,
        );
    }
}
