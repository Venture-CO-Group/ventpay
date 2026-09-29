<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Prepares a development environment file.
 *
 * It generates the secrets a developer machine may own — the application key,
 * the Reverb app triplet, the local Meilisearch key — and nothing else.
 * Provider credentials (Stripe, Számlázz.hu, ventSSO) are human gates: this
 * command never invents them, and it never flips a live switch.
 */
final class VentpayInstallCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:install
        {--env-file= : Target environment file, defaults to the project .env}
        {--dry-run : Report what would change and write nothing}';

    /** @var string */
    protected $description = 'Generate the development secrets ventPay needs to boot with no provider credentials';

    /**
     * Keys this command may generate, with the generator for each.
     *
     * @var array<string, callable(): string>
     */
    private array $generators;

    /**
     * Keys that only a human may fill in — see HUMAN-QUEUE.md.
     *
     * @var list<string>
     */
    private const HUMAN_KEYS = [
        'STRIPE_SECRET',
        'STRIPE_WEBHOOK_SECRET',
        'SZAMLAZZ_AGENT_KEY',
        'VENTSSO_ISSUER',
        'VENTSSO_CLIENT_ID',
        'VENTSSO_CLIENT_SECRET',
        'VENTMAIL_API_KEY',
    ];

    /**
     * Switches that must be false in every non-production environment file.
     *
     * @var list<string>
     */
    private const LIVE_SWITCHES = [
        'PAYMENTS_LIVE',
        'INVOICING_LIVE',
        'FX_LIVE',
        'LEDGER_AUTHORITATIVE',
        'VENTVAULT_ENABLED',
        'VENTMAIL_ENABLED',
    ];

    /**
     * Runtime directories a fresh clone may not carry — git tracks no empty ones.
     *
     * @var list<string>
     */
    private const RUNTIME_DIRECTORIES = [
        'storage/app/private',
        'storage/app/public',
        'storage/framework/cache/data',
        'storage/framework/phpstan',
        'storage/framework/sessions',
        'storage/framework/testing',
        'storage/framework/views',
        'storage/logs',
        'bootstrap/cache',
    ];

    public function handle(): int
    {
        $this->generators = [
            'APP_KEY' => static fn (): string => 'base64:'.base64_encode(random_bytes(32)),
            'REVERB_APP_ID' => static fn (): string => (string) random_int(100_000, 999_999),
            'REVERB_APP_KEY' => static fn (): string => Str::random(20),
            'REVERB_APP_SECRET' => static fn (): string => Str::random(40),
            'MEILISEARCH_KEY' => static fn (): string => Str::random(40),
            'DB_PASSWORD' => static fn (): string => Str::random(32),
            'DB_OWNER_PASSWORD' => static fn (): string => Str::random(32),
        ];

        $envFile = $this->targetFile();

        if ($envFile === null) {
            return self::FAILURE;
        }

        $example = base_path('.env.example');
        $dryRun = (bool) $this->option('dry-run');

        if (! is_file($example)) {
            $this->components->error('.env.example is missing — cannot build an environment file.');

            return self::FAILURE;
        }

        $created = ! is_file($envFile);
        $contents = $created ? (string) file_get_contents($example) : (string) file_get_contents($envFile);

        if ($created) {
            $this->components->info(
                $dryRun
                    ? basename($envFile).' would be created from .env.example'
                    : basename($envFile).' created from .env.example'
            );
        }

        if (($live = $this->liveSwitchesOn($contents)) !== []) {
            $this->components->error(
                'Live switch on in '.basename($envFile).': '.implode(', ', $live).'. '
                .'Flipping one is a human decision (CLAUDE.md 6.), so this command refuses to continue.'
            );

            return self::FAILURE;
        }

        if (in_array(strtolower($this->valueOf($contents, 'SESSION_DRIVER')), ['database'], true)) {
            $this->components->error(
                'SESSION_DRIVER=database in '.basename($envFile).': that driver stores a raw '
                .'client IP (CLAUDE.md 4.12) and ventPay has no sessions table. Set it to redis.'
            );

            return self::FAILURE;
        }

        $generated = [];

        foreach ($this->generators as $key => $generator) {
            if ($this->valueOf($contents, $key) !== '') {
                continue;
            }

            $contents = $this->put($contents, $key, $generator());
            $generated[] = $key;
        }

        if ($dryRun) {
            $this->report($generated, 'would be generated');

            return self::SUCCESS;
        }

        $this->createRuntimeDirectories();

        if (file_put_contents($envFile, $contents) === false) {
            $this->components->error('Could not write '.$envFile.'.');

            return self::FAILURE;
        }

        // The file now holds APP_KEY and DB_PASSWORD. A world-readable .env on
        // a shared machine hands every development secret to any local user.
        if (! chmod($envFile, 0o600)) {
            $this->components->error('Could not restrict permissions on '.$envFile.'.');

            return self::FAILURE;
        }

        $this->writeTestingEnvironment($contents, $envFile);

        $this->report($generated, 'generated');

        return self::SUCCESS;
    }

    /**
     * The test suite runs against PostgreSQL, because row level security is the
     * tenancy boundary and only the real engine can prove it. It needs its own
     * database and the same credentials as the development one, so .env.testing
     * is derived rather than asked for. It is gitignored, like every .env.
     */
    private function writeTestingEnvironment(string $contents, string $envFile): void
    {
        $target = dirname($envFile).'/.env.testing';

        if (is_file($target)) {
            return;
        }

        $lines = ['APP_ENV=testing'];

        foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD', 'DB_OWNER_USERNAME', 'DB_OWNER_PASSWORD'] as $key) {
            $lines[] = $key.'='.$this->valueOf($contents, $key);
        }

        $lines[] = 'DB_DATABASE='.($this->valueOf($contents, 'DB_DATABASE') ?: 'ventpay').'_test';

        if (file_put_contents($target, implode(PHP_EOL, $lines).PHP_EOL) === false) {
            $this->components->warn('Could not write '.basename($target).'.');

            return;
        }

        chmod($target, 0o600);

        $this->components->info(basename($target).' written — the suite has its own database.');
    }

    private function createRuntimeDirectories(): void
    {
        foreach (self::RUNTIME_DIRECTORIES as $directory) {
            $path = base_path($directory);

            if (! is_dir($path) && ! mkdir($path, 0o750, true) && ! is_dir($path)) {
                throw new RuntimeException('Could not create '.$directory.'.');
            }
        }
    }

    private function targetFile(): ?string
    {
        $option = $this->option('env-file');

        if (! is_string($option) || $option === '') {
            return base_path('.env');
        }

        $path = str_starts_with($option, '/') ? $option : base_path($option);
        $directory = realpath(dirname($path));
        $root = realpath(base_path());

        if ($directory === false || $root === false || ! str_starts_with($directory.'/', $root.'/')) {
            $this->components->error('--env-file must point inside the project: '.$option);

            return null;
        }

        // file_put_contents follows a symlink, which would write the secrets
        // wherever the link points.
        if (is_link($path)) {
            $this->components->error('--env-file must not be a symlink: '.$option);

            return null;
        }

        return $path;
    }

    /**
     * @param  list<string>  $generated
     */
    private function report(array $generated, string $verb): void
    {
        if ($generated === []) {
            $this->components->info('Every development secret was already present — nothing to do.');
        } else {
            $this->components->info(count($generated).' development secret(s) '.$verb.': '.implode(', ', $generated));
        }

        $this->newLine();
        $this->components->warn('Provider credentials are human gates and stay empty here:');

        foreach (self::HUMAN_KEYS as $key) {
            $this->line('  · '.$key);
        }

        $this->newLine();
        $this->line('Open gates: see HUMAN-QUEUE.md (make human).');
    }

    /**
     * Switches that are not plainly off.
     *
     * An allowlist, not a denylist: Laravel's Env helper reads "(true)" as
     * true and any non-empty string as truthy, so anything that is not
     * literally false has to count as on.
     *
     * @return list<string>
     */
    private function liveSwitchesOn(string $contents): array
    {
        $on = [];

        foreach (self::LIVE_SWITCHES as $switch) {
            if (! in_array(strtolower($this->valueOf($contents, $switch)), ['false', '(false)', '0', 'off', ''], true)) {
                $on[] = $switch;
            }
        }

        return $on;
    }

    private function valueOf(string $contents, string $key): string
    {
        // The last assignment is the one dotenv honours, so it is the one that
        // decides whether a value is already present.
        if (preg_match_all('/^'.preg_quote($key, '/').'=(.*)$/m', $contents, $matches) < 1) {
            return '';
        }

        $values = $matches[1];

        return trim((string) end($values), " \t\"'");
    }

    private function put(string $contents, string $key, string $value): string
    {
        $line = $key.'='.$value;

        // Replace every assignment, so no stale duplicate is left behind.
        if (preg_match('/^'.preg_quote($key, '/').'=.*$/m', $contents) === 1) {
            return (string) preg_replace('/^'.preg_quote($key, '/').'=.*$/m', $line, $contents);
        }

        return rtrim($contents, "\n")."\n".$line."\n";
    }
}
