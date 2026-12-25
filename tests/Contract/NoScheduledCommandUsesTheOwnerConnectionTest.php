<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

/**
 * The schema owner's password (`owner.env`) reaches only the `ops` container,
 * never the scheduler (HUMAN-QUEUE #174): a scheduled command on the
 * `pgsql_owner` connection fails with a connection error every time it runs.
 * Owner maintenance runs from the host's cron through `ops`
 * (`ventpay:run-owner-maintenance`), never from `routes/console.php`.
 *
 * Two independent ways to catch it: the schedule is introspected (the
 * command's `--connection` default and any explicit argument), and the file is
 * scanned, so a command that reads the owner connection some other way and
 * is scheduled by name is still named here.
 */
function scheduled_owner_commands(): array
{
    $found = [];
    $commands = Artisan::all();

    foreach (app(Schedule::class)->events() as $event) {
        $line = (string) $event->command;

        if (preg_match('/\bventpay:[a-z0-9:-]+/', $line, $match) !== 1) {
            continue;
        }

        $name = $match[0];
        $default = isset($commands[$name]) && $commands[$name]->getDefinition()->hasOption('connection')
            ? $commands[$name]->getDefinition()->getOption('connection')->getDefault()
            : null;

        if (str_contains($line, 'owner') || (is_string($default) && str_contains($default, 'owner'))) {
            $found[] = $name;
        }
    }

    return $found;
}

it('az ütemező egyetlen parancsa sem fut a pgsql_owner kapcsolaton', function () {
    expect(scheduled_owner_commands())->toBe([]);
});

it('az ütemezés-vizsgáló valóban fog: egy owner-kapcsolatos ütemezett parancsot megtalál', function () {
    // Guards the guard: the introspection must see a command that is on the owner connection.
    app(Schedule::class)->command('ventpay:prune-kernel')->daily();

    expect(scheduled_owner_commands())->toContain('ventpay:prune-kernel');
});

it('a routes/console.php szövege sem ütemez owner-kapcsolatos parancsot név szerint', function () {
    $source = (string) file_get_contents(base_path('routes/console.php'));
    $names = [];

    foreach (glob(base_path('app/Console/Commands/*.php')) ?: [] as $file) {
        $code = (string) file_get_contents($file);

        if (preg_match("/protected \\\$signature = '(ventpay:[a-z0-9:-]+)[^']*--connection=pgsql_owner/s", $code, $m) === 1) {
            $names[] = $m[1];
        }
    }

    $scheduled = array_filter($names, fn (string $name): bool => preg_match('/Schedule::command\(\s*\''.preg_quote($name, '/').'\'/', $source) === 1);

    expect($names)->not->toBeEmpty()->and(array_values($scheduled))->toBe([]);
});
