<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Contracts\GatewayAccountRegistration;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The Stripe side of `GatewayAccountRegistration`: GET /v1/account with the
 * configured key. The account's mode is the key's (`sk_test_`/`sk_live_`): a
 * key reaches exactly one mode of one account.
 *
 * Not through `StripeClient`: its every call first asserts that an account is
 * on record — the record this writes.
 */
final class StripeAccountRegistration implements GatewayAccountRegistration
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
    ) {}

    public function register(string $provider, bool $replace = false): string
    {
        if ($provider !== 'stripe') {
            throw new RuntimeException("Registering a '{$provider}' account is not supported.");
        }

        // The bound world's slot (ADR 0004 §9): registering in test reads
        // the test key, in live the live one — each checked against its world.
        $world = $this->tenants->mode();
        $secret = StripeKeyGuard::secretFor($world);
        $mode = $world->value;

        try {
            $response = $this->http->withToken($secret)
                ->withHeaders(['Stripe-Version' => (string) Config::get('ventpay.payments.stripe.api_version')])
                ->timeout(10)
                ->get('https://api.stripe.com/v1/account');
        } catch (ConnectionException) {
            throw new RuntimeException('Stripe could not be reached; nothing was recorded.');
        }

        $accountId = $response->json('id');

        if (! $response->successful() || ! is_string($accountId) || preg_match('/^acct_[A-Za-z0-9]+$/', $accountId) !== 1) {
            throw new RuntimeException('Stripe did not name an account (HTTP '.$response->status().'); nothing was recorded.');
        }

        $displayName = $response->json('settings.dashboard.display_name');
        $displayName = is_string($displayName) && $displayName !== '' ? Str::limit($displayName, 120, '') : 'Stripe '.$accountId;
        $live = $mode === 'live';
        $tenantId = $this->tenants->id();
        $now = Carbon::now();

        DB::transaction(function () use ($accountId, $displayName, $live, $tenantId, $now, $replace): void {
            $existing = DB::table('gateway_accounts')->where('provider', 'stripe')->where('livemode', $live)->lockForUpdate()->first();

            if ($existing !== null) {
                // Same world by the query above; only the account can differ.
                $differs = $existing->external_account_id !== $accountId;

                if ($differs && $replace && DB::table('gateway_account_secrets')->where('tenant_id', $tenantId)->where('account_id', $existing->id)->exists()) {
                    // A stored key was entered for the account on record (ADR 0014): re-pointing the row would leave
                    // that key under another account's name. A person removes it first, on the connectors screen.
                    // Once it is removed the row may move — the source stays `kms`, so no environment key takes over.
                    throw new RuntimeException('This account holds a stored key. Refusing to re-point it: remove it on the connectors screen first, then run --replace.');
                }

                if ($differs && $replace) {
                    DB::table('gateway_accounts')->where('id', $existing->id)->update([
                        'external_account_id' => $accountId, 'livemode' => $live, 'display_name' => $displayName,
                        'verified_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->audit->record(
                        action: 'gateway_account.re_registered',
                        resourceType: 'gateway_account',
                        resourceId: (string) $existing->id,
                        actor: AuditActor::system(),
                        changes: [
                            'from' => ['external_account_id' => $existing->external_account_id, 'livemode' => (bool) $existing->livemode],
                            'to' => ['external_account_id' => $accountId, 'livemode' => $live],
                        ],
                    );

                    return;
                }

                if ($differs) {
                    throw new RuntimeException(
                        "The tenant's recorded Stripe account ({$existing->external_account_id}, "
                        .((bool) $existing->livemode ? 'live' : 'test').') is not the one the configured key '
                        ."reaches ({$accountId}, ".($live ? 'live' : 'test').'). Refusing to re-point it; at go-live '
                        .'a person re-points it with --replace (RUNBOOK).'
                    );
                }

                DB::table('gateway_accounts')->where('id', $existing->id)->update(['verified_at' => $now, 'updated_at' => $now]);

                return;
            }

            $id = (string) Str::uuid();
            DB::table('gateway_accounts')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'provider' => 'stripe',
                'external_account_id' => $accountId, 'livemode' => $live, 'credential_source' => 'env',
                'display_name' => $displayName, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'gateway_account.registered',
                resourceType: 'gateway_account',
                resourceId: $id,
                actor: AuditActor::system(),
                changes: ['provider' => 'stripe', 'external_account_id' => $accountId, 'livemode' => $live],
            );
        });

        return $accountId;
    }
}
