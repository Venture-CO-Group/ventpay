<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\OutboxMoments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final readonly class DatabaseOutboxMoments implements OutboxMoments
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function firstOf(array $eventNames, string $payloadKey, string $value): array
    {
        if (preg_match('/^[a-z_]+$/', $payloadKey) !== 1) {
            // The key goes into a JSON path; nothing but a field name belongs there.
            throw new InvalidArgumentException("'{$payloadKey}' is not a payload field name.");
        }

        if ($eventNames === []) {
            return [];
        }

        // NAMES AND TIMES ONLY: the payload itself (which can carry a customer
        // reference or a short-lived address) never leaves this query.
        $rows = $this->database->connection()->table('outbox_events')
            ->where('tenant_id', $this->tenants->id())
            ->whereIn('name', $eventNames)
            ->whereRaw('payload->>? = ?', [$payloadKey, $value])
            ->selectRaw('name, min(created_at) as first_at')
            ->groupBy('name')
            ->get();

        $moments = [];

        foreach ($rows as $row) {
            $moments[(string) $row->name] = Carbon::parse((string) $row->first_at);
        }

        return $moments;
    }
}
