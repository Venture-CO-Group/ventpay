<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure;

use App\Modules\Identity\Application\ProvisionWorkspaceMember;
use App\Modules\Identity\Domain\Contracts\WorkspaceMemberDirectory;
use App\Modules\Identity\Domain\Contracts\WorkspaceMembers;
use App\Modules\Identity\Domain\MemberView;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Identity\Infrastructure\Eloquent\WorkspaceMember;

final readonly class DatabaseWorkspaceMembers implements WorkspaceMemberDirectory, WorkspaceMembers
{
    public function __construct(private ProvisionWorkspaceMember $provision) {}

    public function record(SsoIdentity $identity): void
    {
        ($this->provision)($identity);
    }

    public function members(): array
    {
        return WorkspaceMember::query()
            ->orderByDesc('last_seen_at')
            ->orderBy('id')
            ->get()
            ->map(fn (WorkspaceMember $m): MemberView => new MemberView(
                $m->name,
                $m->email,
                array_values((array) $m->roles),
                $m->last_seen_at,
            ))
            ->values()
            ->all();
    }
}
