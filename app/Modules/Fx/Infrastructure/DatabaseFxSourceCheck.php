<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\Contracts\FxSourceCheck;
use App\Modules\Fx\Domain\FxSourceStatus;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

final readonly class DatabaseFxSourceCheck implements FxSourceCheck
{
    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function current(): FxSourceStatus
    {
        $source = (string) Config::get('ventpay.fx.provider');
        $maxStale = (int) Config::get('ventpay.fx.max_stale_days', 5);

        if ($source === 'null') {
            // No publisher: its quotations are never stored, so there is
            // nothing whose age could be read.
            return new FxSourceStatus($source, null, null, $maxStale, ConnectionOutcome::NotConfigured);
        }

        // The same filter the converter's reader uses: a row written under a
        // different source is not a quotation this deployment may cite.
        $latest = $this->database->connection()->table('fx_rates')->where('source', $source)->max('quote_date');

        if ($latest === null) {
            return new FxSourceStatus($source, null, null, $maxStale, ConnectionOutcome::Stale);
        }

        $age = max(0, (int) Carbon::parse((string) $latest)->startOfDay()->diffInDays(Date::now()->startOfDay()));

        return new FxSourceStatus(
            $source,
            Carbon::parse((string) $latest)->toDateString(),
            $age,
            $maxStale,
            $age > $maxStale ? ConnectionOutcome::Stale : ConnectionOutcome::Ok,
        );
    }

    public function run(): ConnectionOutcome
    {
        $this->authorization->require('finance', 'fx_source.connection_test');

        $status = $this->current();

        $this->audit->record(
            action: 'fx_source.connection_tested',
            resourceType: 'fx_source',
            resourceId: null,
            actor: $this->actors->actor(),
            changes: ['source' => $status->source, 'outcome' => $status->outcome->value, 'age_days' => $status->ageDays],
        );

        return $status->outcome;
    }
}
