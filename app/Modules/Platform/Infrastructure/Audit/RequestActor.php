<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Audit;

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;

/**
 * Holds the caller for the length of one request or job.
 *
 * Scoped, like the tenant context: a queue worker resets it between jobs, so
 * one job's actor cannot sign another job's writes.
 */
final class RequestActor implements CurrentActor
{
    private ?AuditActor $actor = null;

    /** @var list<string> */
    private array $roles = [];

    public function actor(): AuditActor
    {
        // Unbound means nobody asked for this: a scheduled job, a relay, a
        // console command. That really is the system.
        return $this->actor ?? AuditActor::system();
    }

    public function bind(AuditActor $actor, array $roles = []): void
    {
        $this->actor = $actor;
        $this->roles = $actor->type === 'member' ? $roles : [];
    }

    public function roles(): array
    {
        return $this->roles;
    }

    public function forget(): void
    {
        $this->actor = null;
        $this->roles = [];
    }
}
