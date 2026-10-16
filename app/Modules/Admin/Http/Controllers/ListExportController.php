<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\CsvWriter;
use App\Modules\Admin\Application\GenerateListExport;
use App\Modules\Admin\Application\ListExporter;
use App\Modules\Admin\Domain\AdminExport;
use App\Modules\Admin\Domain\AdminRole;
use App\Modules\Admin\Domain\Contracts\AdminExports;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export of the CURRENT filtered list (UI v2 U5).
 *
 * TWO WAYS, ONE QUESTION. `store` (a POST: Idempotency-Key, audited) answers
 * the filters with either a signed link to a stream — small sets, built
 * while the request is served — or a queued export the screen polls. The
 * threshold is `ventpay.lists.export.sync_max_rows`.
 *
 * THE LINK IS FOR THE ADMINISTRATOR WHO ASKED, AND EXPIRES. A signed URL
 * (short-lived) carries their ventSSO subject, and the download compares it
 * with the signed-in one: a forwarded link is a 403, an expired one is a
 * 403. A queued export's row names its owner and a file expiry; anybody
 * else's id is a 404, as if it were not there.
 *
 * CSV ONLY. XLSX needs a spreadsheet library that is not a dependency yet
 * (a new dependency is the owner's decision); `format` is validated so the
 * request for it is a clear 422 rather than a CSV under another name.
 */
final class ListExportController
{
    public function __construct(
        private readonly ListExporter $exporter,
        private readonly AdminExports $exports,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly TenantContext $tenants,
    ) {}

    public function store(ListQueryRequest $request): JsonResponse
    {
        $request->validate(['format' => ['nullable', 'in:csv']]);

        $criteria = $request->criteria();
        $subject = $request->subject();
        $locale = MoneyDisplay::requestLocale();
        $max = (int) Config::get('ventpay.lists.export.sync_max_rows', 2000);
        $collected = $this->exporter->collect($criteria, $locale, $max);

        if (! $collected['truncated']) {
            $this->audit->record('admin_export.requested', 'admin_export', null, $this->actors->actor(), [
                'list' => $criteria->kind->value, 'delivery' => 'stream', 'rows' => count($collected['rows']),
            ]);

            return response()->json([
                'status' => 'ready',
                'download' => URL::temporarySignedRoute(
                    'admin.exports.stream',
                    now()->addMinutes((int) Config::get('ventpay.lists.export.link_minutes', 15)),
                    ['list' => $criteria->kind->value, 'sub' => $subject, ...$criteria->params()],
                    absolute: false,
                ),
            ]);
        }

        $export = $this->exports->queue($subject, $criteria->kind, 'csv', $criteria->params(), $locale);

        $this->audit->record('admin_export.requested', 'admin_export', $export->id, $this->actors->actor(), [
            'list' => $criteria->kind->value, 'delivery' => 'queued',
        ]);

        GenerateListExport::dispatch($export->id, $this->tenants->id(), $this->tenants->mode());

        return response()->json([
            'status' => 'queued',
            'id' => $export->id,
            'poll' => route('admin.exports.show', ['export' => $export->id], absolute: false),
        ], 202);
    }

    /** The small export, streamed: the signed link `store` handed back. */
    public function stream(ListQueryRequest $request): StreamedResponse
    {
        $criteria = $request->criteria();
        $identity = $request->attributes->get('admin_identity');

        abort_unless($identity instanceof SsoIdentity, 401);
        // The link is the requester's; the role is the list's.
        abort_unless($request->query('sub') === $identity->subject, 403);
        abort_unless(AdminRole::named($criteria->kind->minRole())->satisfiedBy($identity), 403);

        $max = (int) Config::get('ventpay.lists.export.sync_max_rows', 2000);
        $collected = $this->exporter->collect($criteria, MoneyDisplay::requestLocale(), $max);

        // Grew past the threshold since the link was made: ask again, queued.
        abort_if($collected['truncated'], 409);

        $this->audit->record('admin_export.downloaded', 'admin_export', null, $this->actors->actor(), [
            'list' => $criteria->kind->value, 'delivery' => 'stream', 'rows' => count($collected['rows']),
        ]);

        $header = $this->exporter->header($criteria->kind);

        return response()->streamDownload(function () use ($header, $collected): void {
            echo CsvWriter::BOM.CsvWriter::line($header);

            foreach ($collected['rows'] as $row) {
                echo CsvWriter::line($row);
            }
        }, $criteria->kind->value.'-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** The queued export's status, for the screen's polling — and the link once it is ready. */
    public function show(Request $request, string $export): JsonResponse
    {
        $found = $this->exports->find($this->subject($request), $export);

        abort_if($found === null, 404);
        $this->abortUnlessMayRead($request, $found);

        $ready = $found->isDownloadable(CarbonImmutable::now());

        return response()->json([
            'status' => $found->status === 'ready' && ! $ready ? 'expired' : $found->status,
            'rows' => $found->rowCount,
            'download' => $ready ? URL::temporarySignedRoute(
                'admin.exports.download',
                now()->addMinutes((int) Config::get('ventpay.lists.export.link_minutes', 15)),
                ['export' => $found->id, 'sub' => $found->adminSubject],
                absolute: false,
            ) : null,
        ]);
    }

    public function download(Request $request, string $export): StreamedResponse
    {
        $subject = $this->subject($request);

        // The link names its owner too: belt and braces with the row's own check.
        abort_unless($request->query('sub') === $subject, 403);

        $found = $this->exports->find($subject, $export);

        abort_if($found === null, 404);
        $this->abortUnlessMayRead($request, $found);
        abort_unless($found->isDownloadable(CarbonImmutable::now()) && $found->path !== null, 410);

        $disk = Storage::disk('local');

        abort_unless($disk->exists($found->path), 410);

        $this->audit->record('admin_export.downloaded', 'admin_export', $found->id, $this->actors->actor(), [
            'list' => $found->kind->value, 'delivery' => 'queued', 'rows' => $found->rowCount,
        ]);

        return $disk->download($found->path, $found->kind->value.'-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /**
     * The role is the list's, here as in `stream`: the row names the person
     * who asked, not what they may still read. An administrator demoted since
     * (finance to support) keeps their subject and loses the payments list.
     */
    private function abortUnlessMayRead(Request $request, AdminExport $export): void
    {
        $identity = $request->attributes->get('admin_identity');

        abort_unless($identity instanceof SsoIdentity, 401);
        abort_unless(AdminRole::named($export->kind->minRole())->satisfiedBy($identity), 403);
    }

    private function subject(Request $request): string
    {
        $identity = $request->attributes->get('admin_identity');

        return $identity instanceof SsoIdentity ? $identity->subject : abort(401);
    }
}
