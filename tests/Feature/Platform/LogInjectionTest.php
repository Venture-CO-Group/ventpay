<?php

declare(strict_types=1);

use App\Support\Logging\SafeLogTap;
use App\Support\Logging\SafeReason;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * HUMAN-QUEUE #69: a napló nem enged idegen logsort, és nem visz kötött
 * értéket. Döntés (2026-09-27, a tulajdonos megbízásából): JSON-formázó,
 * soronként egy rekord, plusz egy processzor, ami minden sortörés-karaktert
 * látható formára alakít.
 */
beforeEach(function () {
    $this->path = storage_path('logs/injection-'.uniqid().'.log');
    config()->set('logging.channels.probe', [
        'driver' => 'single',
        'path' => $this->path,
        'level' => 'debug',
        'tap' => [SafeLogTap::class],
    ]);
});

afterEach(fn () => @unlink($this->path));

function probe_lines(string $path): array
{
    return array_values(array_filter(explode("\n", (string) file_get_contents($path)), fn (string $line): bool => $line !== ''));
}

it('egy sortörést hordozó context-érték nem ír második fizikai sort', function () {
    Log::channel('probe')->error('Reconciliation failed.', ['reason' => "a\nproduction.CRITICAL: forged"]);

    $lines = probe_lines($this->path);

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->not->toContain("\nproduction");

    $record = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);

    expect($record['message'])->toBe('Reconciliation failed.')
        ->and($record['context']['reason'])->toBe('a\\nproduction.CRITICAL: forged');
});

it('a sorvég-jellegű Unicode-karaktereket is látható formára alakítja, az üzenetben is', function () {
    Log::channel('probe')->warning("egy\u{2028}ketto\u{2029}harom\u{85}negy\rot", ['nested' => ['deep' => "x\ny"]]);

    $lines = probe_lines($this->path);
    $record = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);

    expect($lines)->toHaveCount(1)
        ->and($record['message'])->toBe('egy\\u2028ketto\\u2029harom\\u0085negy\\rot')
        ->and($record['context']['nested']['deep'])->toBe('x\\ny');
});

it('a kivétel-bejegyzés a kötött értékeket és az illesztőprogram üzenetét nem viszi a naplóba', function () {
    config()->set('logging.default', 'probe');

    $previous = new PDOException('SQLSTATE[23505]: Unique violation: DETAIL: Key (email)=(anna@example.test) already exists.');
    $exception = new QueryException('pgsql', 'insert into customers (email) values (?)', ['anna@example.test'], $previous);

    report($exception);

    $contents = (string) file_get_contents($this->path);

    expect($contents)->not->toContain('anna@example.test')
        ->and($contents)->toContain('insert into customers (email) values (?)')
        ->and(probe_lines($this->path))->toHaveCount(1);
});

it('minden kimenő csatorna a biztonságos tapet használja', function () {
    // Nem felsorolás: egy új csatorna, ami tap nélkül kerül be, itt bukik el.
    foreach (config('logging.channels') as $name => $channel) {
        if (in_array($channel['driver'] ?? null, ['stack', null], true) || in_array($name, ['null', 'emergency', 'probe', 'slack'], true)) {
            continue;
        }

        expect(in_array(SafeLogTap::class, $channel['tap'] ?? [], true))->toBeTrue("channel {$name}");
    }
});

it('a lánc mélyén lévő adatbázis-kivétel sem viszi be a kötött értékeket — DeadlockException és becsomagolás', function (Closure $make) {
    config()->set('logging.default', 'probe');

    report($make());

    $contents = (string) file_get_contents($this->path);

    expect($contents)->not->toContain('anna@example.test')
        ->and($contents)->toContain('A database statement failed.');
})->with([
    'deadlock' => [fn () => new DeadlockException(
        'SQLSTATE[40P01]: Deadlock detected (SQL: update customers set email = anna@example.test)', 40001,
        new PDOException('deadlock on anna@example.test'),
    )],
    'becsomagolt' => [fn () => new RuntimeException('wrapped', 0, new QueryException(
        'pgsql', 'insert into customers (email) values (?)', ['anna@example.test'], new PDOException('Key (email)=(anna@example.test)'),
    ))],
]);

it('a kivétel-contextben érkező NEL és bidi-override sem jut nyersen a kimenetbe', function () {
    Log::channel('probe')->warning('Kivétel.', ['exception' => new RuntimeException("a\u{85}b\u{202E}c"), "k\u{85}ey" => 1]);

    $raw = (string) file_get_contents($this->path);

    expect($raw)->not->toContain("\u{85}")
        ->and($raw)->not->toContain("\u{202E}")
        ->and(probe_lines($this->path))->toHaveCount(1);
});

it('a SafeReason az adatbázis-kivételt osztályra és SQLSTATE-re redukálja, az URL query-stringjét levágja', function () {
    $query = new QueryException('pgsql', 'select ?', ['anna@example.test'], new PDOException('x', 0));

    expect(SafeReason::of($query))->not->toContain('anna@example.test')
        ->and(SafeReason::of(new RuntimeException('cURL error for https://hooks.example.test/in?token=abc123 timed out')))
        ->toBe('cURL error for https://hooks.example.test/in?[query removed] timed out')
        ->and(SafeReason::of(new RuntimeException("sor\nhamis")))->toBe('sor\\nhamis');
});
