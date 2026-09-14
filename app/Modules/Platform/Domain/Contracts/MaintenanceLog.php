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
     * `$connection` is not optional, and that is the point.
     *
     * A maintenance command runs on the owner connection, because that is the
     * only role allowed to delete; the trail has to be written inside *that*
     * connection's transaction. Left to the default, it goes to the
     * application connection in autocommit — beside the transaction rather
     * than inside it — and a batch whose deletion then rolls back leaves a row
     * saying five hundred events were removed that are still there.
     *
     * @param  array<string, scalar|null>  $options
     */
    public function record(
        string $connection,
        string $command,
        string $target,
        int $affected,
        AuditActor $actor,
        array $options,
        ?Carbon $cutoff = null,
    ): void;
}
