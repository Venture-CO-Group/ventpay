<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Infrastructure;

use App\Modules\Dunning\Domain\DunningProcess;
use Illuminate\Support\Carbon;

/**
 * A `dunning_processes` row as a `DunningProcess` — in one place, for the
 * write side and the admin browse alike.
 */
final class DunningRows
{
    public static function process(object $row): DunningProcess
    {
        return new DunningProcess(
            id: (string) $row->id,
            billingDocumentId: (string) $row->billing_document_id,
            customerId: (string) $row->customer_id,
            subscriptionId: $row->subscription_id === null ? null : (string) $row->subscription_id,
            state: (string) $row->state,
            attempts: (int) $row->attempts,
            startedAt: Carbon::parse((string) $row->started_at),
            nextAttemptAt: $row->next_attempt_at === null ? null : Carbon::parse((string) $row->next_attempt_at),
            lastFailureCode: $row->last_failure_code === null ? null : (string) $row->last_failure_code,
            endedAt: $row->ended_at === null ? null : Carbon::parse((string) $row->ended_at),
        );
    }
}
