<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain\Contracts;

use App\Modules\Admin\Domain\AdminExport;
use App\Modules\Admin\Domain\ListKind;
use Carbon\CarbonImmutable;

/**
 * Exports of the bound tenant and world. Every read names the requesting
 * administrator: a download link is for the person who asked.
 */
interface AdminExports
{
    /** @param array<string, string> $params */
    public function queue(string $subject, ListKind $kind, string $format, array $params, string $locale): AdminExport;

    /** Null for anything that is not THIS administrator's export here. */
    public function find(string $subject, string $id): ?AdminExport;

    /** For the job: by id alone, inside the tenant and world it was bound to. */
    public function findForJob(string $id): ?AdminExport;

    public function markReady(string $id, string $path, int $rows, CarbonImmutable $expiresAt): void;

    public function markFailed(string $id): void;

    /**
     * Rows past their expiry, handed back and removed — the caller deletes the files.
     *
     * @return list<string> paths of the files to delete
     */
    public function pruneExpired(CarbonImmutable $now): array;
}
