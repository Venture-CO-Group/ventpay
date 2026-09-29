<?php

declare(strict_types=1);

use App\Support\Logging\SafeExceptionHandler;
use App\Support\Logging\SafeFailedJobProvider;
use App\Support\Logging\SafeHorizonJobRepository;
use App\Support\Logging\SafeLogManager;
use App\Support\Logging\SafeLogTap;
use App\Support\Logging\SafeReason;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Laravel\Horizon\Contracts\JobRepository;
use Symfony\Component\Console\Output\BufferedOutput;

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
    // A `slack` HUMAN-QUEUE #81 (c) előtt itt volt kihagyva — egy kimenő
    // csatorna tap nélkül, ugyanaz a rés, amit ez a teszt egyébként fogna.
    // Az `emergency` külön ok: nem a 'tap' konfigot olvassa, a SafeLogManager
    // köti be közvetlenül (lásd alább).
    foreach (config('logging.channels') as $name => $channel) {
        if (in_array($channel['driver'] ?? null, ['stack', null], true) || in_array($name, ['null', 'emergency', 'probe'], true)) {
            continue;
        }

        expect(in_array(SafeLogTap::class, $channel['tap'] ?? [], true))->toBeTrue("channel {$name}");
    }
});

it('a hibakezelő ténylegesen a biztonságos leszármazott — a bootstrap ezt köti be (HUMAN-QUEUE #81 b)', function () {
    expect(app(ExceptionHandler::class))->toBeInstanceOf(SafeExceptionHandler::class);
});

it('a konzolra renderelt kivétel az adatbázis-kivételt SafeReason szerint redukálja, a lánc mélyén is', function () {
    $handler = app(ExceptionHandler::class);
    $output = new BufferedOutput;

    $previous = new PDOException('SQLSTATE[23505]: Key (email)=(anna@example.test) already exists.');
    $exception = new QueryException('pgsql', 'insert into customers (email) values (?)', ['anna@example.test'], $previous);

    $handler->renderForConsole($output, $exception);

    $printed = $output->fetch();

    expect($printed)->not->toContain('anna@example.test')
        ->and($printed)->toContain('SQLSTATE');
});

it('a `log` szolgáltatás ténylegesen a SafeLogManager — a vészhelyzeti naplózó a bootstrap kötése', function () {
    expect(app('log'))->toBeInstanceOf(SafeLogManager::class);
});

it('a vészhelyzeti naplózó is a SafeLogTap-en megy át — nem hagy sortörést a bejegyzésben (HUMAN-QUEUE #81 b)', function () {
    // A beállított alapértelmezett csatorna nem létezik: a LogManager erre a
    // vészhelyzeti naplózóra esik vissza — pontosan az az ág, amit
    // `SafeLogManager::createEmergencyLogger()` fog. Két sor a várt: a
    // LogManager saját "Unable to create configured logger" bejegyzése,
    // aztán a tényleges hívás — mindkettő ezen a naplózón megy át, tehát
    // mindkettőnek biztonságosnak kell lennie.
    $emergencyPath = storage_path('logs/emergency-probe-'.uniqid().'.log');
    config()->set('logging.default', 'nincs-ilyen-csatorna');
    config()->set('logging.channels.emergency.path', $emergencyPath);

    try {
        Log::error("first line\nsecond line, forged");

        $lines = probe_lines($emergencyPath);

        // Pontosan két fizikai sor — nem három: az ágyazott sortörés nem
        // hasított egy harmadikat a naplófájlba.
        expect($lines)->toHaveCount(2);

        foreach ($lines as $line) {
            expect($line)->not->toContain("\nsecond line");
            json_decode($line, flags: JSON_THROW_ON_ERROR);
        }

        $record = json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR);
        expect($record['message'])->toBe('first line\\nsecond line, forged');
    } finally {
        @unlink($emergencyPath);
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

it('a SafeReason a szövegbe ágyazott, Luhn-érvényes kártyaszámot is kitakarja (HUMAN-QUEUE #96 e)', function () {
    // Összefűzve, nem literálként: a titok-szkenner nem tud különbséget tenni
    // a tesztben álló kártyaszám-alak és egy igazi PAN között.
    $pan = str_repeat('4242', 4);

    expect(SafeReason::of(new RuntimeException("Charge failed for card {$pan}, retrying")))
        ->not->toContain($pan)
        ->toContain('[redacted]');
});

it('a SafeReason egy Luhn-érvénytelen, PAN-alakú számsort meghagy — alacsony a téves találat', function () {
    $notPan = str_repeat('1', 16);

    expect(SafeReason::of(new RuntimeException("Order reference {$notPan}")))->toContain($notPan);
});

/**
 * PR #91 review S1 (második kör, mindkét reviewer): a `LuhnCardNumber`
 * korábbi `/u`-s mintája egy érvénytelen UTF-8 bájt mellett `false`-ra
 * futtatta a `preg_match_all`-t, amit a régi kód "nincs jelölt"-ként
 * olvasott — a `SafeReason::of()` és `::fullText()` is EZEN a
 * `maskValid()`-on át takarja a PAN-t, tehát mindkettő öröklte a hibát.
 */
it('a SafeReason::of egy érvénytelen UTF-8 bájt mellett is kitakarja a PAN-t', function () {
    $pan = str_repeat('4242', 4);
    $exception = new RuntimeException("bad utf8 \xC3\x28 card {$pan}");

    expect(SafeReason::of($exception))
        ->not->toContain($pan)
        ->toContain('[redacted]');
});

it('a SafeReason::fullText egy érvénytelen UTF-8 bájt mellett is kitakarja a PAN-t', function () {
    $pan = str_repeat('4242', 4);
    $exception = new RuntimeException("bad utf8 \xC3\x28 card {$pan}");

    expect(SafeReason::fullText($exception))
        ->not->toContain($pan)
        ->toContain('[redacted]');
});

/**
 * PR #91 review S3: a NEM adatbázis-kivétel konzolos útja
 * (`SafeExceptionHandler::renderForConsole()`) eddig a `parent::
 * renderForConsole()`-t hívta — Symfony saját renderelője, a `SafeReason`
 * által ismert URL-hitelesítő/query-levágás és Luhn-maszkolás NÉLKÜL —,
 * ugyanúgy, ahogy a `SafeFailedJobProvider`/`SafeHorizonJobRepository` NEM
 * adatbázis ága is a teljes, szűretlen `(string) $exception`-t tárolta.
 * `SafeReason::fullText()` a megosztott függvény mindhárom helyen.
 */
it('a konzolra renderelt, NEM adatbázis-kivétel is URL-hitelesítőt és Luhn-érvényes PAN-t takar, file:line keretekkel', function () {
    $handler = app(ExceptionHandler::class);
    $output = new BufferedOutput;

    $pan = str_repeat('4242', 4);
    $exception = new RuntimeException(
        "cURL error for https://hooks.example.test/in?token=abc123 timed out, card {$pan} declined"
    );

    $handler->renderForConsole($output, $exception);

    $printed = $output->fetch();

    expect($printed)->not->toContain('token=abc123')
        ->and($printed)->toContain('[query removed]')
        ->and($printed)->not->toContain($pan)
        ->and($printed)->toContain('[redacted]')
        // Csak file:line, nem a nyers verem — a `zend.exception_ignore_args`
        // nélküli környezet is védve marad.
        ->and($printed)->toMatch('/\.php:\d+/');
});

it('a konzolra renderelt, NEM adatbázis-kivétel láncának MINDEN tagja átmegy a takaráson', function () {
    $handler = app(ExceptionHandler::class);
    $output = new BufferedOutput;

    $previous = new RuntimeException('inner: https://hooks.example.test/in?token=deep-secret');
    $exception = new RuntimeException('outer failure', 0, $previous);

    $handler->renderForConsole($output, $exception);

    $printed = $output->fetch();

    expect($printed)->toContain('outer failure')
        ->and($printed)->toContain('inner:')
        ->and($printed)->not->toContain('token=deep-secret')
        ->and($printed)->toContain('[query removed]');
});

it('a queue.failer és a Horizon JobRepository ténylegesen a biztonságos becsomagolt (HUMAN-QUEUE #81 a)', function () {
    expect(app('queue.failer'))->toBeInstanceOf(SafeFailedJobProvider::class)
        ->and(app(JobRepository::class))->toBeInstanceOf(SafeHorizonJobRepository::class);
});
