<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

/**
 * Where one step of a payment's money rail stands. The names are the
 * component's own (`VtMoneyRail`), so the screen maps nothing.
 */
enum RailStepState: string
{
    case Done = 'done';
    case Current = 'current';
    case Pending = 'pending';
    case Failed = 'failed';
}
