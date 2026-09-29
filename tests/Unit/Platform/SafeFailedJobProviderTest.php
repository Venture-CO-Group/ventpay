<?php

declare(strict_types=1);

use App\Support\Logging\SafeFailedJobProvider;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;

/**
 * HUMAN-QUEUE #81 (a): `FailedJobProviderInterface::log()` receives the raw
 * exception, and every stock provider (`database-uuids`, `database`, `file`)
 * stores `(string) $exception` — the FULL `Throwable::__toString()`,
 * message and trace both, straight into a table or file with no DELETE
 * grant tied to it and no tenant column. A `QueryException` bound to a
 * customer's e-mail leaves that e-mail sitting there.
 */
final class FakeFailedJobProvider implements CountableFailedJobProvider, FailedJobProviderInterface, PrunableFailedJobProvider
{
    /** @var array<int, array{connection: string, queue: string, payload: string, exception: mixed}> */
    public array $logged = [];

    public function log($connection, $queue, $payload, $exception)
    {
        $this->logged[] = compact('connection', 'queue', 'payload', 'exception');

        return 'fake-id';
    }

    public function ids($queue = null)
    {
        return [];
    }

    public function all()
    {
        return [];
    }

    public function find($id)
    {
        return null;
    }

    public function forget($id)
    {
        return true;
    }

    public function flush($hours = null): void {}

    public function count($connection = null, $queue = null)
    {
        return count($this->logged);
    }

    public function prune(DateTimeInterface $before)
    {
        return 0;
    }
}

it('egy e-mail kötésű QueryException nem hagy e-mailt a tárolt kivétel-szövegben', function () {
    $inner = new FakeFailedJobProvider;
    $provider = new SafeFailedJobProvider($inner);

    $previous = new PDOException('SQLSTATE[23505]: Key (email)=(anna@example.test) already exists.');
    $exception = new QueryException('pgsql', 'insert into customers (email) values (?)', ['anna@example.test'], $previous);

    $provider->log('redis', 'default', '{"uuid":"job-1"}', $exception);

    $stored = (string) $inner->logged[0]['exception'];

    expect($stored)->not->toContain('anna@example.test')
        ->and($stored)->toContain('SQLSTATE')
        ->and($stored)->toContain(QueryException::class);
});

it('nem adatbázis-kivételnél a teljes szöveg — üzenet és verem — megmarad, csak a sortörés kerül escape-elésre', function () {
    $inner = new FakeFailedJobProvider;
    $provider = new SafeFailedJobProvider($inner);

    $exception = new RuntimeException("business rule violated\nsecond forged line");

    $provider->log('redis', 'default', '{"uuid":"job-2"}', $exception);

    $stored = (string) $inner->logged[0]['exception'];

    expect($stored)->toContain('business rule violated')
        ->and($stored)->not->toContain("\nsecond forged line")
        ->and($stored)->toContain('\\nsecond forged line');
});

it('nem adatbázis-kivételnél az URL-hitelesítőt és a Luhn-érvényes PAN-t is kitakarja a tárolt szövegből (PR #91 review S3)', function () {
    $inner = new FakeFailedJobProvider;
    $provider = new SafeFailedJobProvider($inner);

    $pan = str_repeat('4242', 4);
    $exception = new RuntimeException(
        "cURL error for https://hooks.example.test/in?token=abc123 timed out, card {$pan} declined"
    );

    $provider->log('redis', 'default', '{"uuid":"job-3"}', $exception);

    $stored = (string) $inner->logged[0]['exception'];

    expect($stored)->not->toContain('token=abc123')
        ->and($stored)->toContain('[query removed]')
        ->and($stored)->not->toContain($pan)
        ->and($stored)->toContain('[redacted]');
});

it('minden más metódust változatlanul a becsomagolt szolgáltatónak ad át', function () {
    $inner = new FakeFailedJobProvider;
    $provider = new SafeFailedJobProvider($inner);

    expect($provider->ids())->toBe([])
        ->and($provider->all())->toBe([])
        ->and($provider->find('x'))->toBeNull()
        ->and($provider->forget('x'))->toBeTrue()
        ->and($provider->count())->toBe(0)
        ->and($provider->prune(new DateTimeImmutable))->toBe(0);
});
