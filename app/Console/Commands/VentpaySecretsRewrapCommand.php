<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Application\Secrets\OwnerConnectionRequired;
use App\Modules\Platform\Application\Secrets\RewrapSealedSecrets;
use App\Modules\Platform\Application\Secrets\SealerUnavailable;
use App\Modules\Platform\Application\Secrets\WalksSealedColumns;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use Illuminate\Console\Command;

/**
 * ADR 0014 9., the key rotation runbook: re-wraps every sealed connector secret
 * under the active kid, in batches, printing progress. `--dry-run` re-wraps and
 * verifies in memory and writes nothing. Safe to stop and run again at any
 * time: it only touches rows that are not on the active kid yet.
 *
 * It needs the schema owner (every tenant), so in production it runs in the
 * one-off `ops` container, never on the scheduler — whose containers do not hold
 * the owner's password. It is deliberately NOT part of
 * `ventpay:run-owner-maintenance`: a rotation is a person's decision.
 */
final class VentpaySecretsRewrapCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:secrets:rewrap
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Re-wrap and verify every row without writing}';

    /** @var string */
    protected $description = 'Re-wrap every sealed connector secret under the active key (ADR 0014)';

    public function handle(RewrapSealedSecrets $rewrap, SecretSealer $sealer, SealedColumns $columns, WalksSealedColumns $walk): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            $walk->assertOwnerConnection((string) $this->option('connection'));
        } catch (OwnerConnectionRequired $e) {
            $this->error($e->getMessage().' Nothing was read or changed.');

            return self::FAILURE;
        }

        if (! $sealer->available()) {
            $this->error(SealerUnavailable::message($sealer).' Nothing was changed.');

            return self::FAILURE;
        }

        $this->line(($dryRun ? 'dry run — nothing is written; ' : '').'active kid: '.$sealer->activeKeyId());

        if ($columns->all() === []) {
            $this->info('no sealed column is registered: nothing to rewrap.');

            return self::SUCCESS;
        }

        try {
            $result = $rewrap->run(
                (string) $this->option('connection'),
                $dryRun,
                fn (string $column, array $tally) => $this->line("  {$column}: {$tally['scanned']} scanned…"),
            );
        } catch (SealRefused) {
            $this->error('The key ring is not usable (nothing was changed).');

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($result as $column => $t) {
            $done = $dryRun ? "{$t['rewrapped']} to rewrap" : "{$t['rewrapped']} rewrapped";
            $this->line("{$column}: {$t['scanned']} scanned, {$t['current']} already current, {$done}, {$t['changed']} changed meanwhile, {$t['failed']} failed");
            $failed += $t['failed'];
        }

        if ($failed > 0) {
            $this->error("{$failed} row(s) did not open and stay on their old kid (their ids are in the log: secrets.rewrap_failed).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
