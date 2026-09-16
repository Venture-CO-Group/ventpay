<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use Illuminate\Support\Facades\Config;

/**
 * How long to wait before asking again (specifikáció 13.2).
 *
 * Exponential, with a ceiling, and the ceiling is the part worth arguing about.
 * Doubling without one reaches days by the tenth attempt, and while the
 * document is kept for eight years the customer is waiting for their invoice
 * now — an hour between attempts is already the outer edge of "we are still
 * trying" rather than "we have forgotten".
 *
 * A class rather than a number in a job, because the same schedule has to be
 * readable by whoever is looking at a queue wondering why nothing has moved.
 */
final readonly class RetrySchedule
{
    public function secondsBefore(int $attempt): int
    {
        $base = (int) Config::get('ventpay.invoicing.retry_base_seconds', 60);
        $ceiling = (int) Config::get('ventpay.invoicing.retry_ceiling_seconds', 3_600);

        if ($attempt <= 1) {
            return $base;
        }

        // 2 ** 30 is already past any sane ceiling and the shift is cheap;
        // capping the exponent keeps the multiplication inside an int for any
        // attempt number a caller could reach.
        $doublings = min($attempt - 1, 30);

        return min($base * (2 ** $doublings), $ceiling);
    }
}
