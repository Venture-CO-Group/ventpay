<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/**
 * Keeps the Null driver section of HUMAN-QUEUE.md true.
 *
 * Every Null driver is a promise that something else will happen before go
 * live — an adapter, a credential, a decision by a person. Written by hand
 * that list drifts: a driver gets replaced and its line stays, or a new one
 * arrives and never gets a line. Generated, it cannot.
 *
 * It writes a marked block and nothing else, so the rest of the file stays in
 * human hands. `--check` is the CI form: it reports a stale file and changes
 * nothing.
 */
final class VentpayHumanQueueCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:human-queue
        {--check : Fail if the file is out of date, and write nothing}';

    /** @var string */
    protected $description = 'Write the active Null drivers into HUMAN-QUEUE.md';

    private const START = '<!-- null-drivers:start -->';

    private const END = '<!-- null-drivers:end -->';

    /**
     * capability => [label, config key of the driver, live switch, what live needs]
     *
     * @var array<string, array{string, string, string, string}>
     */
    private const CAPABILITIES = [
        'payments' => ['Fizetés', 'ventpay.payments.driver', 'PAYMENTS_LIVE', 'Stripe adapter (M2) és éles kulcsok — #2'],
        'invoicing' => ['Számlázás', 'ventpay.invoicing.driver', 'INVOICING_LIVE', 'Számlázz.hu Agent adapter (M3) és agent kulcs — #3'],
        'fx' => ['Árfolyam', 'ventpay.fx.provider', 'FX_LIVE', 'MNB adapter (M3) és a hívási forma ellenőrzése — #5'],
        'mail' => ['E-mail', 'ventpay.mail.driver', 'VENTMAIL_ENABLED', 'ventMail bekötése — a ventPay saját mailert nem épít'],
        'files' => ['Fájltárolás', 'ventpay.files.driver', 'VENTVAULT_ENABLED', 'ventVault bekötése — a PDF-archívum nyolc éves megőrzésű'],
    ];

    public function handle(): int
    {
        $path = base_path('HUMAN-QUEUE.md');
        $current = (string) file_get_contents($path);
        $updated = $this->apply($current, $this->block());

        if ($updated === $current) {
            $this->components->info('HUMAN-QUEUE.md is up to date.');

            return self::SUCCESS;
        }

        if ($this->option('check')) {
            $this->components->error(
                'HUMAN-QUEUE.md is out of date. Run `php artisan ventpay:human-queue` and commit the result.'
            );

            return self::FAILURE;
        }

        file_put_contents($path, $updated);
        $this->components->info('HUMAN-QUEUE.md updated.');

        return self::SUCCESS;
    }

    private function block(): string
    {
        $lines = [
            self::START,
            '',
            '## Null driverek — amíg ezek futnak, nincs élesítés',
            '',
            '> Ezt a szakaszt a `php artisan ventpay:human-queue` írja. Kézzel ne szerkeszd.',
            '',
            '| Képesség | Aktív driver | Kapcsoló | Mi kell az élesítéshez |',
            '|---|---|---|---|',
        ];

        foreach (self::CAPABILITIES as [$label, $driverKey, $switch, $needed]) {
            $driver = (string) Config::get($driverKey, 'null');

            if ($driver !== 'null') {
                // A live adapter has no place on a list of things still
                // waiting for a person.
                continue;
            }

            $lines[] = "| {$label} | `null` | `{$switch}` | {$needed} |";
        }

        $lines[] = '';
        $lines[] = self::END;

        return implode("\n", $lines);
    }

    /**
     * Replace the marked block, or append it once. Never twice: the markers
     * are what makes running this a hundred times the same as running it once.
     */
    private function apply(string $contents, string $block): string
    {
        $start = strpos($contents, self::START);
        $end = strpos($contents, self::END);

        if ($start !== false && $end !== false && $end > $start) {
            return substr($contents, 0, $start).$block.substr($contents, $end + strlen(self::END));
        }

        return rtrim($contents)."\n\n".$block."\n";
    }
}
