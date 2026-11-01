<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\NotificationBatch;
use Illuminate\Support\Carbon;

/**
 * A gateway whose notifications can be PULLED as well as pushed (Elavon:
 * `GET /notifications`). The pull is the primary channel where the provider
 * disables a push endpoint after four failed deliveries; each notification
 * read here goes through the same pipeline as a pushed one — stored raw,
 * deduplicated by its id, processed asynchronously, and only ever a reason to
 * ask the provider again (the fourth prohibition).
 */
interface NotificationFeed
{
    /**
     * The notifications created at or after `$since`, oldest first, for the
     * bound world's credential. A bounded number of pages per call; a batch
     * that is not the whole window says so (`complete: false`), and the
     * caller does not move its cursor: the window is read again.
     */
    public function notificationsSince(Carbon $since): NotificationBatch;
}
