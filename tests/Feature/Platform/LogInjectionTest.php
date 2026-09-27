<?php

declare(strict_types=1);

use App\Support\Logging\SafeLogTap;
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

it('a naplózó csatornák mind a biztonságos tapet használják', function () {
    foreach (['single', 'daily', 'stderr'] as $channel) {
        expect(config("logging.channels.{$channel}.tap"))->toContain(SafeLogTap::class);
    }
});
