<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\MrrMovement;
use Illuminate\Support\Carbon;

interface MrrMovementReport
{
    public function between(Carbon $from, Carbon $to): MrrMovement;
}
