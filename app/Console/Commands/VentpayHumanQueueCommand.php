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
        {--check : Fail if the file is out of date, and write nothing}
        {--path= : The file to write (defaults to HUMAN-QUEUE.md)}';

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
        /** @var string|null $option */
        $option = $this->option('path');
        $path = $option ?? base_path('HUMAN-QUEUE.md');

        // Existence first, so a missing file says so rather than being
        // reported as a path outside the repository — both refuse, but only
        // one of the two messages would be true.
        $current = @file_get_contents($path);

        if ($current === false) {
            $this->components->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        if (! $this->insideRepository($path)) {
            // A generator that appends to any writable file is a surprising
            // thing to have lying around, even in a developer tool.
            $this->components->error('The path has to be a Markdown file inside the repository.');

            return self::FAILURE;
        }

        $markers = $this->markerProblem($current);

        if ($markers !== null) {
            // Writing into a file whose markers are damaged is how the block
            // eats the handwritten gates around it. Stop, say what is wrong,
            // and let a person look.
            $this->components->error($markers);

            return self::FAILURE;
        }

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

        if (file_put_contents($path, $updated) === false) {
            $this->components->error("Cannot write {$path}.");

            return self::FAILURE;
        }

        $this->components->info(basename($path).' updated.');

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
     * The markers are what makes running this a hundred times the same as
     * running it once, so anything but "none of them" or "exactly one pair,
     * in order" is a stop, not a thing to work around.
     *
     * Each shape has a way of going wrong quietly: a lost END marker (the
     * likely result of resolving a merge conflict) makes the next run swallow
     * everything between the orphaned START and the freshly appended END —
     * the handwritten gates. A lost START makes every run append another
     * block, so the file grows and --check can never go green again. And two
     * pairs means the second one is never updated, while the command reports
     * the file as current.
     */
    private function insideRepository(string $path): bool
    {
        $resolved = realpath($path);
        // realpath on both sides: a symlinked checkout (/var/www → /data/app,
        // or macOS /tmp → /private/tmp) resolves the file but not the base,
        // and the command would refuse a file inside its own repository.
        $root = realpath(base_path());

        return $resolved !== false
            && $root !== false
            && str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)
            && str_ends_with($resolved, '.md');
    }

    private function markerProblem(string $contents): ?string
    {
        $starts = substr_count($contents, self::START);
        $ends = substr_count($contents, self::END);

        // A mistyped marker (`:start  -->`) counts as neither, so the command
        // would append a second block and leave the stale table above it —
        // no data lost, but two tables and a green --check.
        if (substr_count($contents, 'null-drivers:') !== $starts + $ends) {
            return 'There is a malformed null-driver marker in the file. Fix it by hand.';
        }

        if ($starts === 0 && $ends === 0) {
            return null;
        }

        if ($starts !== 1 || $ends !== 1) {
            return "The null-driver block is damaged: {$starts} start and {$ends} end marker(s), "
                .'expected one of each. Fix them by hand — this command will not write over them.';
        }

        if (strpos($contents, self::END) < strpos($contents, self::START)) {
            return 'The null-driver end marker comes before its start marker. Fix them by hand.';
        }

        return null;
    }

    /**
     * Replace the marked block, or append it once. The caller has already
     * established that the markers are sane.
     */
    private function apply(string $contents, string $block): string
    {
        $start = strpos($contents, self::START);
        $end = strpos($contents, self::END);

        if ($start !== false && $end !== false) {
            return substr($contents, 0, $start).$block.substr($contents, $end + strlen(self::END));
        }

        return rtrim($contents)."\n\n".$block."\n";
    }
}
