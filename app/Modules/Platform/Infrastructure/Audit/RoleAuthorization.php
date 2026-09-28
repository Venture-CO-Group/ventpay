<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Audit;

use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

final readonly class RoleAuthorization implements Authorization
{
    public function __construct(private CurrentActor $actors) {}

    public function require(string $role, string $operation): void
    {
        /** @var list<string> $ranked */
        $ranked = Config::get('ventpay.identity.roles', []);
        $needed = array_search($role, $ranked, true);

        if ($needed === false) {
            throw new InvalidArgumentException("'{$role}' is not a ventPay role.");
        }

        $actor = $this->actors->actor();

        if ($actor->type === 'system') {
            return;
        }

        if ($actor->type === 'member') {
            foreach ($this->actors->roles() as $held) {
                $rank = array_search($held, $ranked, true);

                // A lower index is more authority, as for the admin screens.
                if ($rank !== false && $rank <= $needed) {
                    return;
                }
            }
        }

        throw NotAllowed::operation($operation, $role);
    }
}
