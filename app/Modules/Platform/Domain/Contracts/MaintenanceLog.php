<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Audit\AuditActor;
use Illuminate\Support\Carbon;

/**
 * The trail a maintenance command leaves, where the audit log cannot reach.
 *
 * Separate from AuditLog because the audit is tenant-scoped by design and this
 * is not — see the migration. Everything else about it is the same promise:
 * append-only, and written in the same breath as the work it describes.
 */
interface MaintenanceLog
{
    /**
     * @param  array<string, scalar|null>  $options
     */
    public function record(
        string $command,
        string $target,
        int $affected,
        AuditActor $actor,
        array $options,
        ?Carbon $cutoff = null,
    ): void;
}
