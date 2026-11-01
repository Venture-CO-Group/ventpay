<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * What one read of a provider's notification feed returned, oldest first —
 * and whether it was ALL of the window. An incomplete batch (a list cut at
 * the page limit, or a list that could not be read) must not move the
 * caller's cursor past what it did not see.
 */
final readonly class NotificationBatch
{
    /**
     * @param  list<PolledNotification>  $notifications
     */
    public function __construct(
        public array $notifications,
        public bool $complete,
    ) {}
}
