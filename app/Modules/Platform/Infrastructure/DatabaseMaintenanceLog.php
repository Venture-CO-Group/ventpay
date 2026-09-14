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
        string $command,
        string $target,
        int $affected,
        AuditActor $actor,
        array $options,
        ?Carbon $cutoff = null,
    ): void {
        // On whatever connection the caller is using. A prune runs as the
        // owner, because that is the only role allowed to delete; its trail
        // has to be written in the same transaction as the deletion, or a
        // crash between the two leaves rows gone and nothing saying so.
        $this->database->connection()->table('maintenance_runs')->insert([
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
