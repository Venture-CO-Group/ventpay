<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Audit;

use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Authorization\RoleRank;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;

final readonly class RoleAuthorization implements Authorization
{
    public function __construct(
        private CurrentActor $actors,
        private Application $app,
    ) {}

    public function require(string $role, string $operation): void
    {
        // Asked first, so an unknown role is a programming error everywhere,
        // not only for the callers who happen to be people.
        if (! RoleRank::isRole($role)) {
            throw new InvalidArgumentException("'{$role}' is not a ventPay role.");
        }

        $actor = $this->actors->actor();

        if ($actor->type === 'system' && $this->app->runningInConsole()) {
            // A command, a queue worker, the scheduler. NOT a web request with
            // nobody bound: an unbound actor defaults to the system, and a
            // screen that forgot to bind would otherwise pass every check.
            //
            // True for PHP-FPM today. Under a long-running server (Octane,
            // RoadRunner, FrankenPHP) the SAPI is `cli` and this branch would
            // open for web requests again — switching to one needs this
            // reconsidered.
            return;
        }

        if ($actor->type === 'member' && RoleRank::satisfies($this->actors->roles(), $role)) {
            return;
        }

        throw NotAllowed::operation($operation, $role);
    }
}
