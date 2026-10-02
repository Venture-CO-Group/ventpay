<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Reasons;

use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

final class DatabaseReasons implements Reasons
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
    ) {}

    public function store(string $subjectType, string $subjectId, string $action, string $text): string
    {
        $id = (string) Str::uuid();

        $this->database->connection()->table('reasons')->insert([
            'id' => $id,
            // From the bound context, not from the caller — the same
            // discipline `DatabaseAuditLog::record()` already follows.
            'tenant_id' => $this->tenants->id(),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'action' => $action,
            'text' => $text,
            'created_at' => Date::now(),
        ]);

        return $id;
    }

    public function find(string $id): ?string
    {
        // Row level security already scopes this to the bound tenant; the
        // UUID check is just refusing to send an obviously-wrong value to
        // Postgres rather than letting it throw.
        if (! Str::isUuid($id)) {
            return null;
        }

        $row = $this->database->connection()->table('reasons')->where('id', $id)->first(['text']);

        return $row === null ? null : (string) $row->text;
    }

    public function findMany(array $ids): array
    {
        // The same refusal as `find()`, per id, rather than letting one
        // malformed value turn a page of otherwise-valid references into a
        // Postgres exception.
        $valid = array_values(array_unique(array_filter($ids, fn (string $id): bool => Str::isUuid($id))));

        if ($valid === []) {
            return [];
        }

        return $this->database->connection()->table('reasons')
            ->whereIn('id', $valid)
            ->pluck('text', 'id')
            ->map(fn (mixed $text): string => (string) $text)
            ->all();
    }
}
