<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

final readonly class DatabaseMaintenanceLog implements MaintenanceLog
{
    public function __construct(private DatabaseManager $database) {}

    /**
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
    ): void {
        // The caller's connection, named by the caller. `connection()` with no
        // argument returns the *default* one — the application role — while a
        // prune holds its transaction open on the owner. The insert would
        // succeed there (the role has the grant) and commit on its own, beside
        // the transaction instead of inside it, so a deletion that then rolled
        // back would leave a row claiming it happened.
        $this->database->connection($connection)->table('maintenance_runs')->insert([
            'id' => (string) Str::uuid(),
            'command' => $command,
            'target' => $target,
            'affected' => $affected,
            'cutoff' => $cutoff,
            // The type and not only the id: a scheduled run has no id, and a
            // column that is always null tells whoever reads it nothing at all
            // about who ran the command.
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'options' => (string) json_encode($options),
            'ran_at' => Date::now(),
        ]);
    }
}
