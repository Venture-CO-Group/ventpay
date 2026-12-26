<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Application\Secrets\KekStatus;
use App\Modules\Platform\Application\Secrets\OwnerConnectionRequired;
use App\Modules\Platform\Application\Secrets\SealerUnavailable;
use App\Modules\Platform\Application\Secrets\WalksSealedColumns;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use Illuminate\Console\Command;

/**
 * ADR 0014 9.: rows per kid per sealed column, and for every kid in the ring
 * whether it may be removed (only with 0 rows in every column). Fails when rows
 * sit on a kid the ring does not have, or on an envelope that is not
 * well-formed, or when the ring itself is not usable — a rotation that ends
 * with a failing status is not finished. Never prints a secret, a sealed text
 * or a key.
 *
 * Owner connection, like the rewrap: it counts every tenant.
 */
final class VentpaySecretsKekStatusCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:secrets:kek-status
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Sealed connector secrets per key id, and which old key may leave the ring (ADR 0014)';

    public function handle(KekStatus $status, SecretSealer $sealer, SealedColumns $columns, WalksSealedColumns $walk): int
    {
        try {
            $walk->assertOwnerConnection((string) $this->option('connection'));
        } catch (OwnerConnectionRequired $e) {
            $this->error($e->getMessage().' Nothing was read or changed.');

            return self::FAILURE;
        }

        if (! $sealer->available()) {
            $this->error(SealerUnavailable::message($sealer));

            return self::FAILURE;
        }

        $ring = $sealer->keyIds();
        $active = (string) $sealer->activeKeyId();
        $this->line('key ring: '.implode(', ', $ring)."; active: {$active}");

        if ($columns->all() === []) {
            $this->info('no sealed column is registered: no row sits on any kid.');
        }

        $totals = [];

        foreach ($status->counts((string) $this->option('connection')) as $column => $counts) {
            $this->line($column);

            if ($counts === []) {
                $this->line('  (no sealed rows)');
            }

            foreach ($counts as $kid => $rows) {
                $this->line("  {$kid}: {$rows} row(s)");
                $totals[$kid] = ($totals[$kid] ?? 0) + $rows;
            }
        }

        foreach ($ring as $kid) {
            if ($kid === $active) {
                continue;
            }

            $rows = $totals[$kid] ?? 0; // an all-digit kid is an int array key; the lookup casts the same way

            $rows === 0
                ? $this->info("{$kid} may be removed from the ring: 0 rows in every sealed column (keep it offline until the backups made with it expire).")
                : $this->warn("keep {$kid}: {$rows} row(s) still use it — run ventpay:secrets:rewrap.");
        }

        $orphans = array_diff_key($totals, array_flip($ring));

        foreach ($orphans as $kid => $rows) {
            $this->error($kid === KekStatus::INVALID
                ? "{$rows} row(s) hold an envelope that is not well-formed."
                : "{$rows} row(s) on {$kid}, which is not in the key ring — they cannot be opened. Put {$kid} back into VENTPAY_KMS_KEYS.");
        }

        return $orphans === [] ? self::SUCCESS : self::FAILURE;
    }
}
