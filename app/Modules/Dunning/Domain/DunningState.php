<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

/**
 * Where a dunning process stands. The same five values as the
 * `dunning_processes_state_allowed` CHECK — until the admin screen needed
 * words for them, the only place they were listed. A contract test ties the
 * two together.
 */
enum DunningState: string
{
    case Active = 'active';
    case AwaitingCustomer = 'awaiting_customer';
    case Recovered = 'recovered';
    case Exhausted = 'exhausted';
    case Stopped = 'stopped';

    public function isOpen(): bool
    {
        return $this === self::Active || $this === self::AwaitingCustomer;
    }
}
