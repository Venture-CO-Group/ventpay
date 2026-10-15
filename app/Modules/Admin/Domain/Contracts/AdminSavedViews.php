<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain\Contracts;

use App\Modules\Admin\Domain\AdminSavedView;
use App\Modules\Admin\Domain\ListKind;

/**
 * Saved views of the bound tenant and world, ONE ADMINISTRATOR AT A TIME.
 *
 * Row level security scopes tenant and world; the subject argument scopes
 * the person. There is no method that reads or writes without one, so
 * "somebody else's view" is not a state a caller can reach: it is a view
 * that does not exist for them.
 */
interface AdminSavedViews
{
    /** @return list<AdminSavedView> by name (the timestamps are whole seconds, so "oldest first" would be a coin toss) */
    public function forAdmin(string $subject, ListKind $kind): array;

    public function count(string $subject, ListKind $kind): int;

    /**
     * @param  array<string, string>  $params  already validated for the list
     * @return AdminSavedView|null null when this administrator already has a view of that name for the list
     */
    public function create(string $subject, ListKind $kind, string $name, array $params): ?AdminSavedView;

    /** False when the view is not this administrator's (or the name is taken). */
    public function rename(string $subject, string $id, string $name): bool;

    /** False when the view is not this administrator's. */
    public function delete(string $subject, string $id): bool;
}
