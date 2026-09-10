<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Identity\Infrastructure\Eloquent\WorkspaceMember;
use Illuminate\Support\Facades\Date;

/**
 * Turns a verified ventSSO identity into this tenant's membership row.
 *
 * Idempotent by (tenant, sso_sub): a second login updates, never duplicates.
 * The tenant comes from the bound context, so a caller cannot provision into
 * someone else's workspace.
 */
final class ProvisionWorkspaceMember
{
    public function __invoke(SsoIdentity $identity): WorkspaceMember
    {
        $member = WorkspaceMember::query()
            ->where('sso_sub', $identity->subject)
            ->first();

        $attributes = [
            'email' => $identity->email,
            'name' => $identity->name,
            'roles' => $identity->roles,
            'last_seen_at' => Date::now(),
        ];

        if ($member === null) {
            return WorkspaceMember::create($attributes + ['sso_sub' => $identity->subject]);
        }

        $member->fill($attributes)->save();

        return $member->refresh();
    }
}
