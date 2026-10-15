<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Notifications\NotificationDefinition;

/**
 * A module's customer notifications, declared next to the code that builds
 * their payloads. Registered by tagging the implementation
 * `ventpay.notifications`; Platform collects them into the catalogue.
 */
interface NotificationSource
{
    /**
     * @return list<NotificationDefinition>
     */
    public function notifications(): array;
}
