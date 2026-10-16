<?php

declare(strict_types=1);

namespace App\Modules\Admin\Infrastructure;

use App\Modules\Admin\Domain\AdminExport;
use App\Modules\Admin\Domain\Contracts\AdminExports;
use App\Modules\Admin\Domain\ListKind;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/** `admin_exports`, under the tenant and mode policies. */
final readonly class DatabaseAdminExports implements AdminExports
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function queue(string $subject, ListKind $kind, string $format, array $params, string $locale): AdminExport
    {
        $id = (string) Str::uuid();
        $now = Date::now();

        $this->table()->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'admin_subject' => $subject,
            'list' => $kind->value,
            'format' => $format,
            'params' => json_encode($params, JSON_THROW_ON_ERROR),
            'locale' => $locale,
            'status' => 'queued',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return new AdminExport($id, $subject, $kind, $format, $params, $locale, 'queued', null, null, null);
    }

    public function find(string $subject, string $id): ?AdminExport
    {
        $export = $this->findForJob($id);

        // Somebody else's export is not "forbidden": it does not exist for you.
        return $export !== null && $export->adminSubject === $subject ? $export : null;
    }

    public function findForJob(string $id): ?AdminExport
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $row = $this->table()->where('id', $id)->first();

        if ($row === null) {
            return null;
        }

        /** @var array<string, mixed> $params */
        $params = json_decode((string) $row->params, true, 8, JSON_THROW_ON_ERROR);

        return new AdminExport(
            id: (string) $row->id,
            adminSubject: (string) $row->admin_subject,
            kind: ListKind::from((string) $row->list),
            format: (string) $row->format,
            params: array_map(fn (mixed $v): string => (string) $v, $params),
            locale: (string) $row->locale,
            status: (string) $row->status,
            rowCount: $row->row_count === null ? null : (int) $row->row_count,
            path: $row->path === null ? null : (string) $row->path,
            expiresAt: $row->expires_at === null ? null : CarbonImmutable::parse((string) $row->expires_at),
        );
    }

    public function markReady(string $id, string $path, int $rows, CarbonImmutable $expiresAt): void
    {
        $this->table()->where('id', $id)->update([
            'status' => 'ready', 'path' => $path, 'row_count' => $rows,
            'expires_at' => $expiresAt, 'updated_at' => Date::now(),
        ]);
    }

    public function markFailed(string $id): void
    {
        $this->table()->where('id', $id)->update(['status' => 'failed', 'updated_at' => Date::now()]);
    }

    public function pruneExpired(CarbonImmutable $now): array
    {
        $expired = $this->table()->where('expires_at', '<', $now)->get(['id', 'path']);

        if ($expired->isEmpty()) {
            return [];
        }

        $this->table()->whereIn('id', $expired->pluck('id')->all())->delete();

        return $expired->pluck('path')->filter()->map(fn (mixed $p): string => (string) $p)->values()->all();
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('admin_exports');
    }
}
