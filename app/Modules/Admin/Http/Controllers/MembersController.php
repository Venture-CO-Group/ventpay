<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Identity\Domain\Contracts\WorkspaceMemberDirectory;
use App\Modules\Identity\Domain\MemberView;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The read-only member list (ADR 0006, UI v2 U9): a MIRROR of who has signed in
 * to this tenant, with the roles they had then. The truth is ventSSO's, and
 * nothing here writes — no invite, no role change, no removal (HUMAN-QUEUE #126).
 * The ventSSO subject never leaves.
 */
final class MembersController
{
    /** The terminology of decision D2 over the five configured roles. */
    private const LABELS = [
        'owner' => 'super_admin',
        'admin' => 'billing_admin',
        'finance' => 'billing_admin',
        'support' => 'billing_viewer',
        'readonly' => 'billing_viewer',
    ];

    public function __invoke(AdminScope $scope, WorkspaceMemberDirectory $directory): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $members = $scope->forTenant($tenantId, fn (): array => $directory->members());

        return Inertia::render('Members', [
            'tenant' => $tenantId,
            'source' => 'mirror',
            // TODO: ventSSO — invite, change role and deactivate go through the ventSSO API (HUMAN-QUEUE #126).
            'writable' => false,
            'members' => array_map(fn (MemberView $m): array => [
                'name' => $m->name,
                'email' => $m->email,
                'roles' => $m->roles,
                'roleLabels' => array_values(array_unique(array_filter(array_map(fn (string $role): ?string => self::LABELS[$role] ?? null, $m->roles)))),
                'lastSeenAt' => $m->lastSeenAt?->format('Y-m-d'),
            ], $members),
        ]);
    }
}
