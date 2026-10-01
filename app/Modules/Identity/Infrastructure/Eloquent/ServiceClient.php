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
        // A revocation dated in the future has not happened yet.
        return $this->revoked_at !== null && $this->revoked_at->isPast();
    }
}
