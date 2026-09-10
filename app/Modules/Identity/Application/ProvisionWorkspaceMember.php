<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Identity\Infrastructure\Eloquent\WorkspaceMember;
use Illuminate\Database\UniqueConstraintViolationException;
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
        $attributes = [
            'email' => $identity->email,
            'name' => $identity->name,
            'roles' => $identity->roles,
            'last_seen_at' => Date::now(),
        ];

        try {
            return WorkspaceMember::query()->updateOrCreate(
                ['sso_sub' => $identity->subject],
                $attributes
            );
        } catch (UniqueConstraintViolationException) {
            // Two logins for the same subject can pass the existence check at
            // the same moment. The unique index is the arbiter; the loser reads
            // the winner's row and updates it.
            $member = WorkspaceMember::query()->where('sso_sub', $identity->subject)->firstOrFail();

            $member->fill($attributes)->save();

            return $member;
        }
    }
}
