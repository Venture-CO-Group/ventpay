<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Alerts\OperatorAlert;

/**
 * Telling the operator (owner decision D3, 2026-10-26: e-mail through
 * ventMail to `VENTPAY_ALERT_EMAIL`; empty, or ventMail off → the log only).
 *
 * Never throws: it is called from inside the transaction of the state change
 * an alarm describes, and an alert that cannot go out must not undo that.
 */
interface OperatorAlerts
{
    public function raise(OperatorAlert $alert): void;
}
