<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Eloquent;

use App\Support\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A family application allowed to call ventPay on its own behalf.
 *
 * The credential lives in ventSSO; this row records only what the client is
 * allowed to do here.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $client_id
 * @property string $name
 * @property list<string> $scopes
 * @property string|null $customer_ref_prefix
 * @property list<string>|null $plan_allow_list
 * @property string $credential_status
 * @property Carbon|null $revoked_at
 */
final class ServiceClient extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'service_clients';

    protected $fillable = [
        'client_id', 'name', 'scopes', 'customer_ref_prefix', 'plan_allow_list',
        'credential_status', 'revoked_at',
    ];

    /**
     * Only `DatabaseServiceClients::register()` decides `pending_ventsso`
     * versus `active` for real — its own `insert()` always names
     * `credential_status` explicitly, so this default never reaches that
     * path. It reaches every OTHER way a row gets created: a seeder, a
     * migration backfill, or a test building a fixture directly
     * (`ServiceClient::create([...])`, used throughout the test suite
     * before `credential_status` existed at all) — `active` is what those
     * rows already behaved as before `DevServiceTokenVerifier` learned to
     * check the column (SHOULD #3, wizard packet 1 review), the same
     * reading the migration's own backfill gives every row older than it.
     */
    protected $attributes = [
        'credential_status' => 'active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'plan_allow_list' => 'array',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function isRevoked(): bool
    {
        // A revocation dated in the future has not happened yet. `lte(now())`,
        // not strictly past (SHOULD #3, wizard packet 1 review): a revocation
        // dated exactly now has happened.
        return $this->revoked_at !== null && ! $this->revoked_at->isFuture();
    }
}
