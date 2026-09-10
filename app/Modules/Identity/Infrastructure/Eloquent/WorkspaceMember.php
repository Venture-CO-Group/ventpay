<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Eloquent;

use App\Support\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A person's membership of one tenant.
 *
 * The ventSSO subject is the only identity reference here. No password, no
 * token, no session secret — those belong to ventSSO.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $sso_sub
 * @property string|null $email
 * @property string|null $name
 * @property list<string> $roles
 * @property Carbon|null $last_seen_at
 */
final class WorkspaceMember extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'workspace_members';

    protected $fillable = ['sso_sub', 'email', 'name', 'roles', 'last_seen_at'];

    /**
     * Personal data does not leave through a careless response()->json($member)
     * or an Inertia prop. The API shape is an Http/Resource's decision, made
     * deliberately, not a model's default.
     *
     * @var list<string>
     */
    protected $hidden = ['sso_sub', 'email'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'roles' => 'array',
            'last_seen_at' => 'immutable_datetime',
        ];
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles ?? [], true);
    }
}
