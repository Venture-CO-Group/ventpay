<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

/** Where a cancellation (or an accepted offer) came from (ADR 0009). */
enum CancellationChannel: string
{
    case Api = 'api';
    case Hosted = 'hosted';
    case Admin = 'admin';
}
