<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Reporting\Domain\Accounting\Export\ReportExport;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Contracts\ReportExportJobs;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/** `report_exports`, under the tenant and mode policies. */
final readonly class DatabaseReportExports implements ReportExportJobs
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function insert(string $adminSubject, int $year, int $month, ReportFormat $format, string $locale, ?string $currency = null): ReportExport
    {
        $id = (string) Str::uuid();
        $now = Date::now();

        // `livemode` is the column default: the bound world, and nothing a
        // caller could name differently.
        $this->table()->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'admin_subject' => $adminSubject,
            'period_year' => $year,
            'period_month' => $month,
            'format' => $format->value,
            'locale' => $locale,
            'currency' => $currency,
            'status' => 'queued',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return new ReportExport($id, $adminSubject, $year, $month, $format, $locale, 'queued', null, null, CarbonImmutable::parse($now), $currency);
    }

    public function find(string $adminSubject, string $id): ?ReportExport
    {
        $export = $this->findForJob($id);

        // Somebody else's export is not "forbidden": it does not exist for you.
        return $export !== null && $export->adminSubject === $adminSubject ? $export : null;
    }

    public function youngQueuedStatement(string $adminSubject, string $currency, int $year, int $month, ReportFormat $format, string $locale, CarbonImmutable $notBefore): ?ReportExport
    {
        $row = $this->statementKey($adminSubject, $currency, $year, $month, $format, $locale)
            ->where('status', 'queued')
            ->where('created_at', '>', $notBefore)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first();

        return $row === null ? null : $this->export($row);
    }

    public function failStaleQueuedStatements(string $adminSubject, string $currency, int $year, int $month, ReportFormat $format, string $locale, CarbonImmutable $notBefore): int
    {
        return $this->statementKey($adminSubject, $currency, $year, $month, $format, $locale)
            ->where('status', 'queued')
            ->where('created_at', '<=', $notBefore)
            ->update(['status' => 'failed', 'updated_at' => Date::now()]);
    }

    private function statementKey(string $adminSubject, string $currency, int $year, int $month, ReportFormat $format, string $locale): Builder
    {
        return $this->table()
            ->where('admin_subject', $adminSubject)
            ->where('currency', $currency)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->where('format', $format->value)
            ->where('locale', $locale);
    }

    public function recent(string $adminSubject, int $limit): array
    {
        return $this->listFor($adminSubject, $limit, statements: false);
    }

    public function recentStatements(string $adminSubject, int $limit): array
    {
        return $this->listFor($adminSubject, $limit, statements: true);
    }

    /** @return list<ReportExport> */
    private function listFor(string $adminSubject, int $limit, bool $statements): array
    {
        return $this->table()
            ->where('admin_subject', $adminSubject)
            ->when($statements, fn (Builder $q) => $q->whereNotNull('currency'), fn (Builder $q) => $q->whereNull('currency'))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(max(1, min($limit, 50)))
            ->get()
            ->map(fn (object $row): ReportExport => $this->export($row))
            ->values()->all();
    }

    public function findForJob(string $id): ?ReportExport
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $row = $this->table()->where('id', $id)->first();

        return $row === null ? null : $this->export($row);
    }

    public function markReady(string $id, string $path, CarbonImmutable $expiresAt, bool $provisional): bool
    {
        // Only a queued row becomes ready: a duplicate delivery may have failed it
        // while this run was still going, and a ready row must name a file that exists.
        return $this->table()->where('id', $id)->where('status', 'queued')->update([
            'status' => 'ready', 'path' => $path, 'provisional' => $provisional,
            'expires_at' => $expiresAt, 'updated_at' => Date::now(),
        ]) === 1;
    }

    public function markFailed(string $id): void
    {
        // Only a queued row fails: a finished export is not un-finished by a late failure.
        $this->table()->where('id', $id)->where('status', 'queued')->update(['status' => 'failed', 'updated_at' => Date::now()]);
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

    private function export(object $row): ReportExport
    {
        return new ReportExport(
            id: (string) $row->id,
            adminSubject: (string) $row->admin_subject,
            year: (int) $row->period_year,
            month: (int) $row->period_month,
            format: ReportFormat::from((string) $row->format),
            locale: (string) $row->locale,
            status: (string) $row->status,
            path: $row->path === null ? null : (string) $row->path,
            expiresAt: $row->expires_at === null ? null : CarbonImmutable::parse((string) $row->expires_at),
            createdAt: CarbonImmutable::parse((string) $row->created_at),
            currency: $row->currency === null ? null : trim((string) $row->currency),
        );
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('report_exports');
    }
}
