<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Tax\Domain\HomeRateAssumption;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Loads the standard VAT rates the engine needs (specifikáció 11.4).
 *
 * A command the owner runs, not a seeder and not a migration, and the
 * difference is the point. HUMAN-QUEUE #45 makes loading rates a human act with
 * a source against each row: a seeder would run silently in CI and make the
 * rate table look like something the repository decides, and a migration would
 * freeze into history a number that changes.
 *
 * What the numbers are and where they come from:
 *
 * The Hungarian rate is the owner's own decision of 2026-09-15 — 27%, the
 * standard rate, for domestic supply. The other member states' standard rates
 * are needed because the same decision chose OSS for cross-border consumers:
 * a German consumer is charged the German rate, and without the row the engine
 * refuses rather than inventing one.
 *
 * Those figures are published by the Commission and are correct as far as a
 * public source can make them, which is NOT far enough to invoice on: a rate
 * changed last quarter and not reflected here is a false statement on every
 * affected invoice. They are loaded with that said out loud in the `source`
 * column, and HUMAN-QUEUE #45 stays open until a tax adviser has checked them.
 * The engine cannot tell a confirmed rate from an unconfirmed one — only a
 * person can, which is why the column says which this is.
 */
final class VentpayLoadTaxRatesCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:load-tax-rates
        {--force : Load even though the rates are unconfirmed.}
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Load the standard VAT rates (HUMAN-QUEUE #45 — the figures still need a tax adviser).';

    /**
     * Standard rates in basis points, as published by the European Commission
     * and valid on the date below. Reduced, zero and exempt rates are NOT here:
     * nothing in this system charges them yet, and a rate nobody uses is a
     * number nobody checks.
     *
     * @var array<string, int>
     */
    private const STANDARD = [
        'AT' => 2000, 'BE' => 2100, 'BG' => 2000, 'CY' => 1900, 'CZ' => 2100,
        'DE' => 1900, 'DK' => 2500, 'EE' => 2400, 'ES' => 2100, 'FI' => 2550,
        'FR' => 2000, 'GR' => 2400, 'HR' => 2500, 'HU' => 2700, 'IE' => 2300,
        'IT' => 2200, 'LT' => 2100, 'LU' => 1700, 'LV' => 2100, 'MT' => 1800,
        'NL' => 2100, 'PL' => 2300, 'PT' => 2300, 'RO' => 2100, 'SE' => 2500,
        'SI' => 2200, 'SK' => 2300,
    ];

    /**
     * The window these figures are loaded for.
     *
     * Not "today" and not open-ended from the beginning of time: the rate a
     * document charged is reconstructed from the row that was in force on its
     * day of supply, so the window is what makes the citation mean anything.
     * Estonia is why this is worth saying — it moved from 22% to 24% on
     * 2025-07-01, and a row claiming to be valid from 2020 would answer a 2024
     * invoice with a 2026 rate.
     */
    private const VALID_FROM = '2026-01-01';

    private const SOURCE = 'Európai Bizottság közzététele; tulajdonosi döntés 2026-09-15 — ADÓTANÁCSADÓI MEGERŐSÍTÉSRE VÁR (#45)';

    public function handle(): int
    {
        // The owner connection, because the application role has only SELECT on
        // this table and should keep it that way: the table is global, so a
        // write reachable from a request path would be one tenant's bug
        // changing every tenant's VAT.
        $database = $this->database();

        $home = (string) Config::get('ventpay.tax.home_country');

        $this->warn('These rates have NOT been confirmed by a tax adviser (HUMAN-QUEUE #45).');
        $this->line('An invoice carries whatever is in this table to a tax authority.');

        if ($this->option('force') !== true && ! $this->confirm('Load them anyway?', false)) {
            return self::FAILURE;
        }

        $loaded = 0;
        $skipped = 0;

        try {
            // All or nothing. Loading row by row left the operator reading
            // "the load did not run" while every tenant's VAT table had filled
            // up behind the message — and a single overlapping row stopped it
            // partway with a raw Postgres error, six countries in.
            $database->transaction(function () use ($database, $home, &$loaded, &$skipped): void {
                foreach (self::STANDARD as $country => $bps) {
                    // ANY row for that country and kind, not just an open-ended
                    // one. A closed window is an ordinary correction, and it
                    // overlaps ours just as surely — looking only for open rows
                    // meant walking into the exclusion constraint.
                    if ($database->table('tax_rates')->where('country', $country)->where('kind', 'standard')->exists()) {
                        // Never overwritten. A rate already on file was put
                        // there by somebody, possibly after advice, and this
                        // command is not entitled to replace it — a correction
                        // closes the old window and opens a new one, which is a
                        // separate and deliberate act.
                        $skipped++;

                        continue;
                    }

                    $database->table('tax_rates')->insert([
                        'id' => (string) Str::uuid(),
                        'country' => $country,
                        'kind' => 'standard',
                        'rate_bps' => $bps,
                        'valid_from' => self::VALID_FROM,
                        'valid_to' => null,
                        'source' => self::SOURCE,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $loaded++;
                }

                $violations = HomeRateAssumption::violations($database->table('tax_rates')->get(), $home);

                if ($violations !== []) {
                    // Thrown rather than returned, so the rows go back with it.
                    // The assumption breaking is the moment the domestic
                    // shortcut stops being safe, and a half-loaded table is not
                    // the state to leave anybody in while they think about it.
                    throw new RuntimeException(implode('; ', $violations));
                }
            });
        } catch (QueryException $e) {
            // First, because QueryException extends RuntimeException: the other
            // order swallows it silently and reports a schema refusal as a
            // broken assumption.
            //
            // The schema refused a row. Nothing is loaded, and the operator
            // gets the constraint rather than a stack trace.
            $this->error('The database refused a rate: '.$e->getCode().'. Nothing was loaded.');

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $this->error(
                "The domestic shortcut's assumption no longer holds — the engine accepts a {$home} VAT "
                .'number without verification because inventing one costs MORE tax, and it now costs less:'
            );
            $this->line('  '.$e->getMessage());
            $this->line('Nothing was loaded.');

            return self::FAILURE;
        }

        $this->info("{$loaded} rate(s) loaded, {$skipped} already on file.");

        return self::SUCCESS;
    }

    private function database(): ConnectionInterface
    {
        $name = $this->option('connection');

        return DB::connection(is_string($name) && $name !== '' ? $name : 'pgsql_owner');
    }
}
