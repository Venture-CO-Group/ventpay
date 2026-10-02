<?php

declare(strict_types=1);

use App\Console\Commands\VentpayPruneKernelCommand;
use App\Support\Database\TenantPolicy;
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

        // Szóhatárral, nem részsztringgel. A puszta `str_contains` a
        // `ProcessGatewayEvent::dispatch()`-ot is `Event::dispatch()`-nak
        // olvasta — egy queue job feladása pedig nem az, amit ez az őr tilt.
        // A bővebb minta nem lazább: pontosan a Facade-ot és a segédfüggvényt
        // fogja, viszont nem egy osztálynév végét.
        foreach (['/(?<![A-Za-z0-9_])Event::dispatch\(/', '/(?<![A-Za-z0-9_])event\(new /', '/->dispatch\(new /'] as $pattern) {
            if (preg_match($pattern, $contents) === 1) {
                $offenders[] = $file->getRelativePathname().' → '.$pattern;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('egy modul osztálya sem veszi fel a Dispatchable trait-et', function () {
    // A szóhatárra szűkített minta egy rést hagyott: a korábbi részsztring
    // véletlenül elkapta a `…Event::dispatch(` alakot is, tehát egy
    // `PaymentSucceededEvent::dispatch($id)` eddig elbukott. A szándék nem a
    // hívás alakja, hanem az, hogy az outbox az egyetlen út — ezt a trait
    // jelenléte mondja meg, nem a hívási hely.
    //
    // A queue jobok nem ezt a trait-et használják:
    // `Illuminate\Foundation\Bus\Dispatchable` a munkáé,
    // `Illuminate\Foundation\Events\Dispatchable` az eseményé.
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules'))->name('*.php');

    foreach ($finder as $file) {
        if (str_contains($file->getContents(), 'Illuminate\\Foundation\\Events\\Dispatchable')) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
});

it('van mit őriznie ennek a tesztnek', function () {
    // A mintát elgépelve az előző állítás vákuumban igaz. A három alak, amit
    // tiltania kell, és a kettő, amit nem szabad összetévesztenie vele.
    $patterns = [
        '/(?<![A-Za-z0-9_])Event::dispatch\(/',
        '/(?<![A-Za-z0-9_])event\(new /',
        '/->dispatch\(new /',
    ];

    $forbidden = [
        'Event::dispatch(new SubscriptionRenewed($id));',
        'event(new SubscriptionRenewed($id));',
        '$this->bus->dispatch(new SubscriptionRenewed($id));',
    ];

    foreach ($forbidden as $line) {
        $caught = array_filter($patterns, fn (string $p): bool => preg_match($p, $line) === 1);

        expect($caught)->not->toBe([], "átcsúszott: {$line}");
    }

    // Egy job feladása és egy saját nevű esemény-osztály nem ugyanaz.
    foreach (['ProcessGatewayEvent::dispatch($id);', 'ProcessGatewayEvent::dispatch($this->id);'] as $line) {
        $caught = array_filter($patterns, fn (string $p): bool => preg_match($p, $line) === 1);

        expect($caught)->toBe([], "téves találat: {$line}");
    }
});

it('az append-only táblák grantje írja elő az append-only-t, nem trigger', function () {
    // A spec 17.2 szerint: INSERT igen, UPDATE/DELETE nem — granttel.
    // `gateway_account_stops` (HUMAN-QUEUE #95 b, e; PR #101 review, SHOULD 4):
    // one row per stop/resume event, never updated or deleted. `reasons`
    // (HUMAN-QUEUE #72, #95 c): the application role may store a free-text
    // reason and read it back, never update or delete one — pruning is the
    // owner connection's job alone (`ventpay:prune-kernel`).
    $appendOnly = ['audit_logs', 'gateway_account_stops', 'reasons'];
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

it('a tenant-policy nem oszt ki tág privilégiumot', function (string $privilege) {
    // Az 'all' és a 'truncate' érvényes azonosító, és bármelyik csendben
    // visszavonná egy append-only tábla garanciáját.
    expect(fn () => TenantPolicy::apply('audit_logs', [$privilege]))
        ->toThrow(RuntimeException::class);
})->with(['all', 'truncate', 'references', 'trigger']);

it('az outbox kísérletszáma nem csordulhat túl a dead letter előtt', function () {
    /** @var list<int> $schedule */
    $schedule = config('ventpay.outbox.retry_minutes');

    // A dead letter az ütemterv végén jön, tehát a számláló néhány tucat
    // kísérletnél megáll — nem huszonhárom nap múlva egy smallint határán.
    expect(count($schedule))->toBeLessThan(20)
        ->and($schedule)->toBe([1, 5, 30, 120, 360, 1440]);
});

it('a kernel táblái megőrzési szabállyal élnek', function () {
    expect(config('ventpay.retention.idempotency_grace_hours'))->toBeInt()
        ->and(config('ventpay.retention.outbox_days'))->toBeInt();

    // A törlési út létezik, és nem a kérés-úton.
    expect(class_exists(VentpayPruneKernelCommand::class))->toBeTrue();
});
