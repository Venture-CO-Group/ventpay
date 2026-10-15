<?php

declare(strict_types=1);

namespace App\Modules\Admin\Infrastructure;

use App\Modules\Admin\Domain\AdminSavedView;
use App\Modules\Admin\Domain\Contracts\AdminSavedViews;
use App\Modules\Admin\Domain\ListKind;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * `admin_saved_views`, under the tenant and mode policies; the person is the
 * `admin_subject` predicate, written on EVERY statement below.
 */
final readonly class DatabaseAdminSavedViews implements AdminSavedViews
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function forAdmin(string $subject, ListKind $kind): array
    {
        return $this->mine($subject)->where('list', $kind->value)
            ->orderBy('name')->orderBy('id')->get()
            ->map(fn (object $row): AdminSavedView => $this->view($row))
            ->all();
    }

    public function count(string $subject, ListKind $kind): int
    {
        return $this->mine($subject)->where('list', $kind->value)->count();
    }

    public function create(string $subject, ListKind $kind, string $name, array $params): ?AdminSavedView
    {
        $now = Date::now();
        $id = (string) Str::uuid();

        try {
            // A savepoint-less insert would poison an enclosing transaction on
            // the unique violation; `insertOrIgnore` is `on conflict do nothing`.
            $written = $this->table()->insertOrIgnore([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'admin_subject' => $subject,
                'list' => $kind->value,
                'name' => $name,
                'params' => json_encode($params, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $written === 1 ? new AdminSavedView($id, $kind, $name, $params) : null;
    }

    public function rename(string $subject, string $id, string $name): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }

        // One statement: the name is free for THIS administrator on THIS list,
        // or nothing changes. A unique violation inside a transaction would
        // poison it; asking in the same statement does not.
        return $this->database->connection()->affectingStatement(
            'update admin_saved_views set name = ?, updated_at = ?
             where id = ? and admin_subject = ?
               and not exists (
                   select 1 from admin_saved_views other
                   where other.admin_subject = admin_saved_views.admin_subject
                     and other.list = admin_saved_views.list
                     and other.name = ? and other.id <> admin_saved_views.id)',
            [$name, Date::now(), $id, $subject, $name],
        ) === 1;
    }

    public function delete(string $subject, string $id): bool
    {
        return Str::isUuid($id) && $this->mine($subject)->where('id', $id)->delete() === 1;
    }

    private function view(object $row): AdminSavedView
    {
        /** @var array<string, mixed> $params */
        $params = json_decode((string) $row->params, true, 8, JSON_THROW_ON_ERROR);

        return new AdminSavedView(
            id: (string) $row->id,
            kind: ListKind::from((string) $row->list),
            name: (string) $row->name,
            params: array_map(fn (mixed $v): string => (string) $v, $params),
        );
    }

    private function mine(string $subject): Builder
    {
        return $this->table()->where('admin_subject', $subject);
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('admin_saved_views');
    }
}
