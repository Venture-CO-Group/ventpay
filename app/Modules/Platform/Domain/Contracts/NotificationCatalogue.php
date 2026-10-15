<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Notifications\NotificationDefinition;

/**
 * Every customer notification ventPay can send through ventMail.
 */
interface NotificationCatalogue
{
    /**
     * @return list<NotificationDefinition>
     */
    public function all(): array;

    public function find(string $event): ?NotificationDefinition;
}
