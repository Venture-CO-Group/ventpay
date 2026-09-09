<?php

declare(strict_types=1);

$compose = fn (): string => (string) file_get_contents(base_path('docker-compose.yml'));

it('a compose fájl a zárt stack minden szolgáltatását tartalmazza', function () use ($compose) {
    $yaml = $compose();

    foreach (['app:', 'horizon:', 'postgres:', 'redis:', 'meilisearch:', 'caddy:'] as $service) {
        expect($yaml)->toContain($service);
    }
});

it('a PostgreSQL 17-es, a stack nem csúszik el', function () use ($compose) {
    expect($compose())->toMatch('/image:\s*postgres:17/');
});

it('a Caddy noindexre állítja a fejlécet', function () {
    $caddyfile = (string) file_get_contents(base_path('docker/caddy/Caddyfile'));

    expect($caddyfile)->toContain('X-Robots-Tag')
        ->and($caddyfile)->toContain('noindex');
});

it('a példa env fájlban egyetlen szolgáltatói titok sincs kitöltve', function () {
    $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES) ?: [];
    $filled = [];

    foreach ($lines as $line) {
        foreach ([
            'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET', 'SZAMLAZZ_AGENT_KEY',
            'VENTSSO_ISSUER', 'VENTSSO_CLIENT_ID', 'VENTSSO_CLIENT_SECRET',
            'APP_KEY', 'MEILISEARCH_KEY', 'REVERB_APP_KEY', 'REVERB_APP_SECRET',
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
