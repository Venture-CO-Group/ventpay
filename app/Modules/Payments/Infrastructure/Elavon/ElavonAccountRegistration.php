<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Elavon;

use App\Modules\Payments\Domain\Contracts\GatewayAccountRegistration;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The Elavon side of `GatewayAccountRegistration`: `GET /merchants` and
 * `GET /processor-accounts` with the bound world's credential.
 *
 * The provider says which merchant the credential reaches, and whether it is
 * a DEMO merchant. Elavon keys carry no mode, so `isDemo` is the provider's
 * own word on the world: a production merchant behind the sandbox slot, or a
 * demo one behind the production slot, is refused here — before anything is
 * recorded, and so before anything can be charged.
 *
 * Not through `ElavonClient`: its every call first asserts that an account is
 * on record — the record this writes.
 */
final class ElavonAccountRegistration implements GatewayAccountRegistration
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
    ) {}

    public function register(string $provider, bool $replace = false): string
    {
        if ($provider !== 'elavon') {
            throw new RuntimeException("Registering a '{$provider}' account is not supported.");
        }

        $world = $this->tenants->mode();
        $live = $world->isLive();
        $credentials = ElavonCredentials::for($world);

        $merchants = $this->read($credentials, 'merchants');
        $merchant = $merchants[0] ?? null;
        $merchantId = is_array($merchant) && is_string($merchant['id'] ?? null) ? $merchant['id'] : null;

        if ($merchantId === null || preg_match('/^[A-Za-z0-9]{1,64}$/', $merchantId) !== 1) {
            throw new RuntimeException('Elavon did not name a merchant for this credential; nothing was recorded.');
        }

        if (! array_key_exists('isDemo', $merchant) || ! is_bool($merchant['isDemo'])) {
            throw new RuntimeException('Elavon did not say whether the merchant is a demo one; nothing was recorded.');
        }

        if ($merchant['isDemo'] === $live) {
            throw new RuntimeException(
                'The Elavon merchant behind the '.($live ? 'production' : 'sandbox').' credential is '
                .($merchant['isDemo'] ? 'a demo' : 'a production').' merchant. Refusing to record it: a credential '
                .'in the wrong slot is how a test charge takes real money.'
            );
        }

        $processor = $this->read($credentials, 'processor-accounts')[0] ?? null;
        $currency = is_array($processor) && is_string($processor['settlementCurrencyCode'] ?? null) && preg_match('/^[A-Z]{3}$/', $processor['settlementCurrencyCode']) === 1
            ? $processor['settlementCurrencyCode'] : null;

        if (is_array($processor) && ($processor['isThreeDSecureEnabled'] ?? null) === false) {
            // The card page asks for 3-D Secure; a processor account without
            // it saves cards no issuer will honour merchant-initiated.
            Log::warning('The Elavon processor account has 3-D Secure switched off; ask Elavon to enable it.', ['merchant' => $merchantId]);
        }

        $name = is_string($merchant['legalName'] ?? null) && $merchant['legalName'] !== '' ? $merchant['legalName'] : 'Elavon '.$merchantId;
        $displayName = Str::limit($name.($currency === null ? '' : " ({$currency})"), 120, '');
        $tenantId = $this->tenants->id();
        $now = Carbon::now();

        DB::transaction(function () use ($merchantId, $displayName, $live, $tenantId, $now, $replace): void {
            $existing = DB::table('gateway_accounts')->where('provider', 'elavon')->where('livemode', $live)->lockForUpdate()->first();

            if ($existing !== null) {
                $differs = $existing->external_account_id !== $merchantId;

                if ($differs && ! $replace) {
                    throw new RuntimeException(
                        "The tenant's recorded Elavon merchant ({$existing->external_account_id}) is not the one the "
                        ."configured credential reaches ({$merchantId}). Refusing to re-point it; a person re-points it with --replace."
                    );
                }

                DB::table('gateway_accounts')->where('id', $existing->id)->update(array_filter([
                    'external_account_id' => $differs ? $merchantId : null,
                    'display_name' => $displayName,
                    'verified_at' => $now,
                    'updated_at' => $now,
                ], static fn (mixed $value): bool => $value !== null));

                if ($differs) {
                    $this->audit->record(
                        action: 'gateway_account.re_registered',
                        resourceType: 'gateway_account',
                        resourceId: (string) $existing->id,
                        actor: AuditActor::system(),
                        changes: ['from' => ['external_account_id' => $existing->external_account_id], 'to' => ['external_account_id' => $merchantId, 'livemode' => $live]],
                    );
                }

                return;
            }

            $id = (string) Str::uuid();
            DB::table('gateway_accounts')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'provider' => 'elavon',
                'external_account_id' => $merchantId, 'livemode' => $live, 'credential_source' => 'env',
                'display_name' => $displayName, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'gateway_account.registered',
                resourceType: 'gateway_account',
                resourceId: $id,
                actor: AuditActor::system(),
                changes: ['provider' => 'elavon', 'external_account_id' => $merchantId, 'livemode' => $live],
            );
        });

        return $merchantId;
    }

    /**
     * @param  array{alias: string, secret: string, base: string}  $credentials
     * @return list<mixed>
     */
    private function read(array $credentials, string $path): array
    {
        try {
            $response = $this->http->withBasicAuth($credentials['alias'], $credentials['secret'])
                ->withHeaders(['Accept' => 'application/json;charset=UTF-8', 'Accept-Version' => '1'])
                ->timeout(15)
                ->get($credentials['base'].'/'.$path);
        } catch (ConnectionException) {
            throw new RuntimeException('Elavon could not be reached; nothing was recorded.');
        }

        $items = $response->json('items');

        if (! $response->successful() || ! is_array($items)) {
            throw new RuntimeException("Elavon did not answer {$path} (HTTP {$response->status()}); nothing was recorded.");
        }

        return array_values($items);
    }
}
