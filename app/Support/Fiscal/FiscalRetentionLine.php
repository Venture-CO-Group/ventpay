<?php

declare(strict_types=1);

namespace App\Support\Fiscal;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

/**
 * The instant fiscal documents older than this may be pruned (M6.6b —
 * HUMAN-QUEUE #10, #12, #50, #79): this tenant's own financial year end,
 * `fiscal_years + fiscal_margin_years` years back.
 *
 * `ventpay:prune-fiscal` and `ventpay:archive-pending-to-vault` share this
 * class rather than each computing its own copy of the formula — a retention
 * setting change that reached one command's boundary and not the other's
 * would let the transfer command create a fresh copy of a document prune is
 * about to remove, or the reverse.
 */
final class FiscalRetentionLine
{
    public static function for(string $timezone): Carbon
    {
        $years = (int) Config::get('ventpay.retention.fiscal_years');
        $margin = max(0, (int) Config::get('ventpay.retention.fiscal_margin_years', 1));

        // The tenant's own New Year, not UTC's: a Budapest document from
        // 00:30 on 1 January is still 31 December in UTC.
        return Date::now()
            ->setTimezone($timezone !== '' ? $timezone : 'UTC')
            ->startOfYear()
            ->subYears($years + $margin)
            ->utc();
    }
}
