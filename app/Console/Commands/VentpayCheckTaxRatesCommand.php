<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Tax\Domain\HomeRateAssumption;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Checks the loaded tax rates against the assumptions the engine makes of them.
 *
 * This exists because a contract test cannot see the rates. They are loaded by
 * a person, into a real database, with a source against each row (HUMAN-QUEUE
 * #45) — so the table is empty in the repository and stays empty in CI, and an
 * assertion written against it passes by describing nothing.
 *
 * Run it after loading or changing rates. It is the answer to "how do we know
 * the domestic shortcut is still safe", and the answer has to live where the
 * rates do.
 */
final class VentpayCheckTaxRatesCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:check-tax-rates';

    /** @var string */
    protected $description = 'Check the loaded tax rates against the tax engine\'s assumptions.';

    public function handle(): int
    {
        $home = (string) Config::get('ventpay.tax.home_country');
        $rates = DB::table('tax_rates')->get();

        if ($rates->isEmpty()) {
            // Not a pass. An empty table means no foreign currency invoice can
            // be issued at all, and saying "ok" here would be the same silence
            // the contract test used to produce.
            $this->warn('No tax rates are loaded. Nothing can be invoiced until they are (HUMAN-QUEUE #45).');

            return self::FAILURE;
        }

        $violations = HomeRateAssumption::violations($rates, $home);

        if ($violations !== []) {
            $this->error(
                "The domestic shortcut's assumption no longer holds. The engine accepts a {$home} VAT number "
                .'without verification because inventing one costs the customer MORE tax; where another '
                ."state's rate is higher during a shared period, it costs them less, and the difference is "
                .'a shortfall nobody is told about:'
            );

            foreach ($violations as $violation) {
                $this->line('  '.$violation);
            }

            return self::FAILURE;
        }

        $this->info("{$rates->count()} rate(s) loaded; the home country's rate leads every overlapping period.");

        return self::SUCCESS;
    }
}
