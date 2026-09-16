<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

/**
 * Minden sor, amire munkát teszünk, dolgozva is van.
 *
 * Egy `onQueue('invoicing')` egy sztring. Ha nincs mögötte supervisor, a job
 * hibátlanul beáll a sorba és ott is marad — nincs kivétel, nincs hibás job,
 * a Horizon felülete zöld. Élesben ez úgy néz ki, hogy a számlák egyszerűen
 * nem állnak ki, és ezt senki nem tudja meg.
 */
it('minden deklarált sorhoz tartozik Horizon supervisor', function () {
    $declared = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        preg_match_all(
            "/const QUEUE = '([a-z0-9\-]+)'/i",
            (string) file_get_contents($file->getPathname()),
            $matches
        );

        foreach ($matches[1] as $queue) {
            $declared[$queue] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($declared)->not->toBeEmpty();

    /** @var array<string, array{queue: list<string>}> $supervisors */
    $supervisors = Config::get('horizon.defaults', []);

    $worked = [];
    foreach ($supervisors as $supervisor) {
        foreach ($supervisor['queue'] ?? [] as $queue) {
            $worked[] = $queue;
        }
    }

    $unworked = [];

    foreach ($declared as $queue => $source) {
        if (! in_array($queue, $worked, true)) {
            $unworked[] = "{$queue} ({$source})";
        }
    }

    expect($unworked)->toBe([], 'Egyetlen supervisor sem dolgozza: '.implode(', ', $unworked));
});
