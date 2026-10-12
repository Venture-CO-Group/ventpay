<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\InvoicePreviews;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * `invoice_previews`: tenant-scoped (RLS), append-only by grant.
 */
final class DatabaseInvoicePreviews implements InvoicePreviews
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function record(string $externalId, string $nullLabel, string $kind, string $documentReference, array $payload): void
    {
        DB::table('invoice_previews')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'external_id' => $externalId,
            'null_label' => $nullLabel,
            'kind' => $kind,
            'document_reference' => $documentReference,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => Carbon::now(),
        ]);
    }

    public function latest(int $limit): array
    {
        $rows = DB::table('invoice_previews')
            ->where('tenant_id', $this->tenants->id())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 100)))
            ->get(['null_label', 'kind', 'document_reference', 'payload', 'created_at']);

        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $row->payload, true, 32, JSON_THROW_ON_ERROR);
            $out[] = [
                'null_label' => (string) $row->null_label,
                'kind' => (string) $row->kind,
                'document_reference' => (string) $row->document_reference,
                'created_at' => (string) $row->created_at,
                ...$payload,
            ];
        }

        return $out;
    }
}
