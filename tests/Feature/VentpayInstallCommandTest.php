<?php

declare(strict_types=1);

use Illuminate\Support\Str;

beforeEach(function () {
    $this->envFile = base_path('storage/framework/testing/env-'.Str::random(8));
    @mkdir(dirname((string) $this->envFile), 0o777, true);
});

afterEach(function () {
    @unlink((string) $this->envFile);
});

/** @return array<string, string> */
function env_pairs(string $path): array
{
    $pairs = [];

    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $pairs[$key] = $value;
    }

    return $pairs;
}

it('a hiányzó env fájlt a példából hozza létre', function () {
    expect(file_exists((string) $this->envFile))->toBeFalse();

    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    expect(file_exists((string) $this->envFile))->toBeTrue();
});

it('generál APP_KEY-t a megfelelő hosszban', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    $key = env_pairs((string) $this->envFile)['APP_KEY'];

    $raw = base64_decode(Str::after($key, 'base64:'), true);

    // strlen, not Pest's multibyte toHaveLength: these are raw key bytes.
    expect($key)->toStartWith('base64:')
        ->and($raw)->toBeString()
        ->and(strlen((string) $raw))->toBe(32);
});

it('generál fejlesztői titkot minden dev kulcsra, egymástól különbözőt', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    $pairs = env_pairs((string) $this->envFile);
    $generated = [];

    foreach (['REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET', 'MEILISEARCH_KEY'] as $key) {
        expect($pairs)->toHaveKey($key)
            ->and($pairs[$key])->not->toBe('');

        $generated[] = $pairs[$key];
    }

    expect($generated)->toHaveCount(count(array_unique($generated)));
});

it('nem tölt ki egyetlen szolgáltatói hitelesítő adatot sem', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    $pairs = env_pairs((string) $this->envFile);

    foreach ([
        'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET', 'SZAMLAZZ_AGENT_KEY', 'VENTMAIL_API_KEY',
        'VENTSSO_ISSUER', 'VENTSSO_CLIENT_ID', 'VENTSSO_CLIENT_SECRET',
    ] as $key) {
        expect($pairs[$key])->toBe('', "{$key} nem maradt üres");
    }
});

it('nem billenti át az éles kapcsolókat', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    $pairs = env_pairs((string) $this->envFile);

    foreach ([
        'PAYMENTS_LIVE', 'INVOICING_LIVE', 'FX_LIVE',
        'LEDGER_AUTHORITATIVE', 'VENTVAULT_ENABLED', 'VENTMAIL_ENABLED',
    ] as $switch) {
        expect($pairs[$switch])->toBe('false', "{$switch} nem false");
    }
});

it('hibával leáll, ha az env fájlban éles kapcsoló van bekapcsolva', function () {
    copy(base_path('.env.example'), (string) $this->envFile);
    file_put_contents(
        (string) $this->envFile,
        str_replace('PAYMENTS_LIVE=false', 'PAYMENTS_LIVE=true', (string) file_get_contents((string) $this->envFile))
    );

    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertFailed();
});

it('idempotens: a második futás nem változtat a fájlon', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();
    $first = (string) file_get_contents((string) $this->envFile);

    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    expect(file_get_contents((string) $this->envFile))->toBe($first);
});

it('a --dry-run nem ír fájlt', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile, '--dry-run' => true])
        ->assertSuccessful();

    expect(file_exists((string) $this->envFile))->toBeFalse();
});

it('nem írja ki a generált titkot a kimenetre', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    $pairs = env_pairs((string) $this->envFile);
    $output = Artisan::output();

    foreach (['APP_KEY', 'REVERB_APP_SECRET', 'MEILISEARCH_KEY'] as $key) {
        expect($output)->not->toContain($pairs[$key]);
    }
});

it('emlékeztet a nyitott emberi kapukra', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])
        ->expectsOutputToContain('HUMAN-QUEUE.md')
        ->assertSuccessful();
});

it('létrehozza a futásidejű könyvtárakat, amiket a git nem követ', function () {
    $probe = base_path('storage/framework/views');

    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    expect(is_dir($probe))->toBeTrue()
        ->and(is_dir(base_path('storage/logs')))->toBeTrue()
        ->and(is_dir(base_path('bootstrap/cache')))->toBeTrue();
});

it('generál fejlesztői adatbázis-jelszót', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    $password = env_pairs((string) $this->envFile)['DB_PASSWORD'];

    expect($password)->not->toBe('')
        ->and(strlen($password))->toBeGreaterThanOrEqual(32);
});

it('megtagadja a futást, ha a session driver database', function () {
    copy(base_path('.env.example'), (string) $this->envFile);
    file_put_contents(
        (string) $this->envFile,
        str_replace('SESSION_DRIVER=redis', 'SESSION_DRIVER=database', (string) file_get_contents((string) $this->envFile))
    );

    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertFailed();
});

it('az env fájlt csak a tulajdonos olvashatja', function () {
    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    expect(substr(sprintf('%o', fileperms((string) $this->envFile)), -3))->toBe('600');
});

it('nem ír a projekten kívülre', function () {
    $this->artisan('ventpay:install', ['--env-file' => '/tmp/ventpay-outside.env'])->assertFailed();

    expect(file_exists('/tmp/ventpay-outside.env'))->toBeFalse();
});

it('nem követi a symlinket', function () {
    $target = base_path('storage/framework/testing/symlink-target.env');
    $link = base_path('storage/framework/testing/symlink.env');
    file_put_contents($target, "APP_KEY=untouched\n");
    @unlink($link);
    symlink($target, $link);

    $this->artisan('ventpay:install', ['--env-file' => $link])->assertFailed();

    expect(file_get_contents($target))->toBe("APP_KEY=untouched\n");

    @unlink($link);
    @unlink($target);
});

it('bekapcsolt kapcsolónak veszi azt is, ami nem pontosan false', function (string $value) {
    copy(base_path('.env.example'), (string) $this->envFile);
    file_put_contents(
        (string) $this->envFile,
        str_replace('PAYMENTS_LIVE=false', "PAYMENTS_LIVE={$value}", (string) file_get_contents((string) $this->envFile))
    );

    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertFailed();
})->with(['true', '(true)', '1', 'yes', 'on', 'maybe', 'TRUE']);

it('a tesztkészlethez külön env fájlt ír, saját adatbázissal', function () {
    $testing = dirname((string) $this->envFile).'/.env.testing';
    @unlink($testing);

    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    $pairs = env_pairs($testing);

    expect($pairs['APP_ENV'])->toBe('testing')
        ->and($pairs['DB_DATABASE'])->toBe('ventpay_test')
        ->and($pairs['DB_PASSWORD'])->toBe(env_pairs((string) $this->envFile)['DB_PASSWORD'])
        ->and(substr(sprintf('%o', fileperms($testing)), -3))->toBe('600');

    @unlink($testing);
});

it('a meglévő teszt env fájlt nem írja felül', function () {
    $testing = dirname((string) $this->envFile).'/.env.testing';
    file_put_contents($testing, "APP_ENV=testing\nDB_DATABASE=kezzel_allitva\n");

    $this->artisan('ventpay:install', ['--env-file' => $this->envFile])->assertSuccessful();

    expect(env_pairs($testing)['DB_DATABASE'])->toBe('kezzel_allitva');

    @unlink($testing);
});
