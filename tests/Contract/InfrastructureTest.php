<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/**
 * @return array<string, mixed>
 */
function compose(): array
{
    /** @var array<string, mixed> $parsed */
    $parsed = Yaml::parseFile(base_path('docker-compose.yml'));

    return $parsed;
}

/**
 * @return array<string, array<string, mixed>>
 */
function compose_services(): array
{
    /** @var array<string, array<string, mixed>> $services */
    $services = compose()['services'] ?? [];

    return $services;
}

/**
 * Environment entries, whether written as a map or as a KEY=value list.
 *
 * @param  array<string, mixed>  $service
 * @return array<string, string>
 */
function compose_environment(array $service): array
{
    $environment = $service['environment'] ?? [];
    $pairs = [];

    if (is_array($environment)) {
        foreach ($environment as $key => $value) {
            if (is_string($key)) {
                $pairs[$key] = (string) $value;

                continue;
            }

            if (is_string($value) && str_contains($value, '=')) {
                [$name, $entry] = explode('=', $value, 2);
                $pairs[$name] = $entry;
            }
        }
    }

    return $pairs;
}

it('a compose fájl a zárt stack minden szolgáltatását tartalmazza', function () {
    expect(array_keys(compose_services()))
        ->toEqualCanonicalizing(['app', 'horizon', 'reverb', 'postgres', 'redis', 'meilisearch', 'caddy']);
});

it('a PostgreSQL 17-es, a stack nem csúszik el', function () {
    expect(compose_services()['postgres']['image'] ?? '')->toStartWith('postgres:17');
});

it('egyetlen szolgáltatás sem éget be jelszót vagy kulcsot', function () {
    $hardcoded = [];

    foreach (compose_services() as $name => $service) {
        foreach (compose_environment($service) as $key => $value) {
            $secretish = (bool) preg_match('/(PASSWORD|SECRET|MASTER_KEY|_KEY)$/', $key);

            if ($secretish && $value !== '' && ! str_starts_with($value, '$')) {
                $hardcoded[] = "{$name}.{$key}={$value}";
            }
        }
    }

    expect($hardcoded)->toBe([]);
});

it('minden publikált port a loopbackre kötött', function () {
    $published = [];

    foreach (compose_services() as $name => $service) {
        foreach ((array) ($service['ports'] ?? []) as $mapping) {
            $published[] = [$name, (string) $mapping];
        }
    }

    expect($published)->not->toBeEmpty();

    foreach ($published as [$name, $mapping]) {
        expect($mapping)->toStartWith('127.0.0.1:', "{$name} nem loopbackre publikál: {$mapping}");
    }
});

it('az app egészségpróbája az alkalmazás bootolását is méri', function () {
    $test = compose_services()['app']['healthcheck']['test'] ?? [];

    expect(implode(' ', (array) $test))
        ->toContain('artisan')
        ->toContain('9000');
});

it('a függő szolgáltatások egészséges appra várnak', function (string $service) {
    expect(compose_services()[$service]['depends_on']['app']['condition'] ?? null)
        ->toBe('service_healthy');
})->with(['horizon', 'reverb', 'caddy']);

it('a Caddy noindexre állítja a fejlécet', function () {
    $caddyfile = (string) file_get_contents(base_path('docker/caddy/Caddyfile'));

    expect($caddyfile)->toContain('X-Robots-Tag')
        ->and($caddyfile)->toContain('noindex');
});

it('a dev vhost noindexet és Basic Authot kényszerít', function () {
    $caddyfile = (string) file_get_contents(base_path('docker/caddy/Caddyfile.dev'));

    expect($caddyfile)->toContain('basic_auth')
        ->and($caddyfile)->toContain('noindex')
        ->and($caddyfile)->toContain('dev.ventpay.app');
});

it('a dev vhost a hitelesítő adatot env-ből olvassa', function () {
    $caddyfile = (string) file_get_contents(base_path('docker/caddy/Caddyfile.dev'));

    // A bcrypt hash in the repo is still a secret in the repo.
    expect($caddyfile)->not->toMatch('/\$2[aby]\$\d{2}\$/')
        ->and($caddyfile)->toContain('{$DEV_BASIC_AUTH');
});

it('a példa env fájlban egyetlen szolgáltatói titok sincs kitöltve', function () {
    $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES) ?: [];
    $filled = [];

    foreach ($lines as $line) {
        foreach ([
            'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET', 'SZAMLAZZ_AGENT_KEY', 'VENTMAIL_API_KEY',
            'VENTSSO_ISSUER', 'VENTSSO_CLIENT_ID', 'VENTSSO_CLIENT_SECRET',
            'APP_KEY', 'MEILISEARCH_KEY', 'REVERB_APP_KEY', 'REVERB_APP_SECRET',
            'DB_PASSWORD', 'DEV_BASIC_AUTH_USER', 'DEV_BASIC_AUTH_HASH',
        ] as $key) {
            if ($line !== "{$key}=" && str_starts_with($line, "{$key}=")) {
                $filled[] = $key;
            }
        }
    }

    expect($filled)->toBe([]);
});

it('a példa env fájlban minden éles kapcsoló hamis', function () {
    $env = (string) file_get_contents(base_path('.env.example'));

    foreach ([
        'PAYMENTS_LIVE', 'INVOICING_LIVE', 'FX_LIVE',
        'LEDGER_AUTHORITATIVE', 'VENTVAULT_ENABLED', 'VENTMAIL_ENABLED',
    ] as $switch) {
        expect($env)->toContain("{$switch}=false");
    }
});

it('a konfiguráció env() hívást csak a config könyvtárban használ', function () {
    $offenders = [];

    foreach (['app', 'routes', 'database'] as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir)));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if (preg_match('/(?<![\w:>$])env\s*\(/', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $file->getPathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a web-tier naplója a /m/pay lekérdezését is kitakarja — a Stripe a return_url-re payment_intent_client_secret-et fűz', function () {
    $caddyfile = (string) file_get_contents(base_path('docker/prod/caddy/Caddyfile.web'));
    preg_match_all('/^\s*regexp "([^"]+)" "([^"]+)"$/m', $caddyfile, $rules, PREG_SET_ORDER);
    expect($rules)->not->toBeEmpty();

    // Caddy's multi_regexp applies the rules in order; the patterns are plain enough for PCRE.
    $logged = function (string $uri) use ($rules): string {
        foreach ($rules as [, $pattern, $replacement]) {
            $uri = preg_replace('~'.str_replace('~', '\~', $pattern).'~', $replacement, $uri) ?? $uri;
        }

        return $uri;
    };

    foreach (['/m/pay/done', '/m/pay/canceled', '/m/pay/abcDEF123', '/M/Pay/done', '/m%2Fpay/done', '/index.php/m/pay/done'] as $path) {
        $line = $logged($path.'?payment_intent=pi_3Abc&payment_intent_client_secret=pi_3Abc_secret_XYZ&redirect_status=succeeded');

        expect($line)->not->toContain('secret')->and($line)->not->toContain('payment_intent')->and($line)->not->toContain('?');
    }
});
