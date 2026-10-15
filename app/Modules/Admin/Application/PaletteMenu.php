<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Domain\AdminRole;
use App\Modules\Identity\Domain\SsoIdentity;

/**
 * The palette's two non-search sections, built on the SERVER and cut by role
 * (ADR 0010): "Go to" (the screens) and "Actions". A role never even receives
 * the entry for a screen that would 403 it — the client only translates keys.
 *
 * The screen roles mirror `routes/admin.php`; `AdminRouteRolesTest` pins those,
 * and `PaletteMenuTest` pins that this table agrees with them.
 */
final class PaletteMenu
{
    /** @var list<array{key: string, href: string, role: string}> */
    private const SCREENS = [
        ['key' => 'dashboard', 'href' => '/admin', 'role' => 'readonly'],
        ['key' => 'subscriptions', 'href' => '/admin/subscriptions', 'role' => 'readonly'],
        ['key' => 'customers', 'href' => '/admin/customers', 'role' => 'support'],
        ['key' => 'documents', 'href' => '/admin/documents', 'role' => 'finance'],
        ['key' => 'payments', 'href' => '/admin/payments', 'role' => 'finance'],
        ['key' => 'dunning', 'href' => '/admin/dunning', 'role' => 'finance'],
        ['key' => 'ledger', 'href' => '/admin/ledger', 'role' => 'finance'],
        ['key' => 'tokens', 'href' => '/admin/tokens', 'role' => 'finance'],
        ['key' => 'catalog', 'href' => '/admin/catalog', 'role' => 'finance'],
        ['key' => 'integrations', 'href' => '/admin/integrations', 'role' => 'admin'],
        ['key' => 'audit', 'href' => '/admin/audit', 'role' => 'admin'],
        ['key' => 'connectors', 'href' => '/admin/connectors', 'role' => 'owner'],
        ['key' => 'platform', 'href' => '/admin/platform', 'role' => 'owner'],
    ];

    /** @var list<array{key: string, role: string}> */
    private const ACTIONS = [
        ['key' => 'switchMode', 'role' => 'readonly'],
        ['key' => 'markAllRead', 'role' => 'readonly'],
    ];

    /**
     * @return array{go: list<array{key: string, href: string}>, actions: list<array{key: string}>}
     */
    public static function for(SsoIdentity $identity, bool $wizardEnabled): array
    {
        $allowed = fn (string $role): bool => AdminRole::named($role)->satisfiedBy($identity);

        $go = [];

        foreach (self::SCREENS as $screen) {
            // ADR 0003: with the wizard switched off its routes 404.
            if ($screen['key'] === 'integrations' && ! $wizardEnabled) {
                continue;
            }

            if ($allowed($screen['role'])) {
                $go[] = ['key' => $screen['key'], 'href' => $screen['href']];
            }
        }

        $actions = [];

        foreach (self::ACTIONS as $action) {
            if ($allowed($action['role'])) {
                $actions[] = ['key' => $action['key']];
            }
        }

        return ['go' => $go, 'actions' => $actions];
    }
}
