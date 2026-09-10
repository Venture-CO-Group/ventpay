<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;

it('a modulok nem dispatchelnek eseményt az outbox megkerülésével', function () {
    // Az outbox egyetlen indoka, hogy ne legyen olyan pillanat, amikor az
    // esemény elment, de az állapot nem. Egy közvetlen dispatch ezt a rést
    // pontosan visszahozza.
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules'))->name('*.php');

    foreach ($finder as $file) {
        // A relay maga hivatott kiküldeni, amit az outbox tárol.
        if (str_contains($file->getPathname(), 'Infrastructure/Outbox')) {
            continue;
        }

        $contents = $file->getContents();

        foreach (['Event::dispatch(', 'event(new ', '->dispatch(new '] as $needle) {
            if (str_contains($contents, $needle)) {
                $offenders[] = $file->getRelativePathname().' → '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('az append-only táblák grantje írja elő az append-only-t, nem trigger', function () {
    // A spec 17.2 szerint: INSERT igen, UPDATE/DELETE nem — granttel.
    $appendOnly = ['audit_logs'];
    $violations = [];

    foreach ($appendOnly as $table) {
        foreach (['update', 'delete'] as $privilege) {
            /** @var object{granted: bool} $result */
            $result = DB::selectOne(
                'select has_table_privilege(?, ?, ?) as granted',
                [config('ventpay.tenancy.app_role'), $table, $privilege]
            );

            if ($result->granted) {
                $violations[] = "{$table}: {$privilege}";
            }
        }
    }

    expect($violations)->toBe([]);
})->group('database');

it('az idempotencia-válasz nem jsonb oszlopban él', function () {
    // A jsonb normalizálja a whitespace-t és a kulcssorrendet, tehát a „bitre
    // azonos válasz" ígéretet megtörné.
    $migration = file_get_contents(
        base_path('database/migrations/2026_09_10_120000_create_idempotency_keys_table.php')
    );

    expect($migration)->toContain("text('response_body')")
        ->and($migration)->not->toContain("jsonb('response_body')");
});

it('az idempotencia-tár a DB-t használja, nem cache-t', function () {
    $store = file_get_contents(
        base_path('app/Modules/Platform/Infrastructure/Idempotency/DatabaseIdempotencyStore.php')
    );

    expect($store)->not->toContain('Cache::')
        ->and($store)->not->toContain('cache(');
});

it('a lapozás cursor alapú, nem offset', function () {
    $offenders = [];
    $finder = (new Finder)->files()->in([base_path('app/Modules'), base_path('app/Support')])->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach (['->paginate(', '->offset(', '->skip('] as $needle) {
            if (str_contains($contents, $needle)) {
                $offenders[] = $file->getRelativePathname().' → '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});
