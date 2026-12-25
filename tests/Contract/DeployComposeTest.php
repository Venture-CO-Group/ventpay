<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * A trust boxos release (deploy/compose.prod.yml) szerződése: minden
 * konténernek van memóriakorlátja (kemény szabály 7), a kiszolgáló konténerek
 * nem kapják meg a séma-tulajdonos jelszavát, és minden Horizon supervisor
 * pontosan egy worker-konténerben fut — egy kimaradt supervisor egy sor, amit
 * senki nem dolgoz.
 */
function prod_compose(): array
{
    return Yaml::parseFile(base_path('deploy/compose.prod.yml'), Yaml::PARSE_CUSTOM_TAGS);
}

it('minden szolgáltatásnak memóriakorlátja van, a megadott keretekkel', function () {
    $limits = array_map(fn (array $s) => $s['mem_limit'] ?? null, prod_compose()['services']);

    expect($limits)->toMatchArray([
        'app' => '1g', 'worker' => '512m', 'worker-io' => '512m', 'scheduler' => '256m', 'web' => '128m', 'ops' => '512m',
    ]);

    $data = Yaml::parseFile(base_path('deploy/compose.data.yml'));
    expect($data['services']['redis']['mem_limit'])->toBe('256m');
});

it('host portot semmi nem publikál, és :latest image nincs', function () {
    foreach (prod_compose()['services'] as $name => $service) {
        expect($service)->not->toHaveKey('ports', "{$name} publishes a host port");
        expect((string) ($service['image'] ?? ''))->not->toContain(':latest');
    }
});

it('a séma-tulajdonos jelszava (owner.env) csak az ops konténerbe jut', function () {
    foreach (prod_compose()['services'] as $name => $service) {
        $files = (array) ($service['env_file'] ?? []);
        expect(in_array('owner.env', $files, true))->toBe($name === 'ops', "{$name} and owner.env");
    }
});

it('minden Horizon supervisor pontosan egy worker-konténerben fut', function () {
    $assigned = [];
    foreach (prod_compose()['services'] as $name => $service) {
        $list = $service['environment']['HORIZON_SUPERVISORS'] ?? null;
        if ($list === null) {
            continue;
        }
        foreach (explode(',', (string) $list) as $supervisor) {
            $assigned[] = trim($supervisor);
        }
    }

    sort($assigned);
    $all = array_keys(Config::get('horizon.defaults'));
    sort($all);

    expect($assigned)->toBe($all);
});

it('a szűrt Horizon-konfiguráció minden környezetben csak létező supervisort nevez', function () {
    // Horizon minden környezet tervét felépíti; egy kiszűrt supervisorra
    // hivatkozó környezet a worker indulását töri el ("Undefined array key
    // connection"), és a deploy visszagörget.
    $process = new Process(['php', '-r', '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $defaults = array_keys(config("horizon.defaults"));
        foreach (config("horizon.environments") as $env => $plan) {
            foreach (array_keys($plan) as $name) {
                if (! in_array($name, $defaults, true)) { fwrite(STDERR, "$env:$name"); exit(1); }
            }
        }
        echo implode(",", $defaults);
    '], base_path(), ['APP_ENV' => 'testing', 'HORIZON_SUPERVISORS' => 'ventpay-default,ventpay-mail']);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->isSuccessful())->toBeTrue()
        ->and(explode(',', trim($process->getOutput())))->toEqualCanonicalizing(['ventpay-default', 'ventpay-mail']);
});

/**
 * M7.2: Reverb in production is OPTIONAL. It is a profile-gated service: a
 * plain `docker compose up` (which is what deploy.sh runs) starts no Reverb,
 * and the owner turns it on with COMPOSE_PROFILES=realtime in the box's .env
 * (D8, server capacity). Off, the bell polls.
 */
it('a Reverb opcionális: profilhoz kötött, korlátozott, nem publikál portot, és nincs rajta titok', function () {
    $reverb = prod_compose()['services']['reverb'] ?? null;

    expect($reverb)->not->toBeNull()
        ->and($reverb['profiles'])->toBe(['realtime'])
        ->and($reverb['mem_limit'])->toBe('256m')
        ->and($reverb['command'])->toBe(['reverb'])
        ->and($reverb)->not->toHaveKey('ports')
        // Not the schema owner's, and no database: Reverb only relays.
        ->and((array) ($reverb['env_file'] ?? []))->not->toContain('owner.env')
        ->and($reverb['networks'])->not->toContain('trust-db');

    // No other service is gated by the realtime profile, and none REQUIRES reverb.
    foreach (prod_compose()['services'] as $name => $service) {
        expect($service['depends_on']['reverb'] ?? null)->toBeNull("{$name} depends on reverb");
    }
});

it('a web réteg csak a /app útvonalat adja át a Reverbnek, a többit nem érinti', function () {
    $caddyfile = (string) file_get_contents(base_path('docker/prod/caddy/Caddyfile.web'));

    expect($caddyfile)->toContain('@reverb path /app /app/*')
        ->and($caddyfile)->toContain('reverse_proxy reverb:8080');
});

it('a Reverb-szerep az entrypointban és az egészségellenőrzésben is szerepel', function () {
    expect((string) file_get_contents(base_path('docker/prod/entrypoint.sh')))->toContain('reverb:start')
        ->and((string) file_get_contents(base_path('docker/prod/healthcheck.sh')))->toContain('reverb)');
});

it('a production.env.example és az init-env.sh ugyanazt a Reverb-kulcskészletet nevezi, titok nélkül', function () {
    $keys = ['BROADCAST_CONNECTION', 'REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET', 'REVERB_HOST', 'REVERB_PORT', 'REVERB_SCHEME'];
    $example = (string) file_get_contents(base_path('deploy/production.env.example'));
    $init = (string) file_get_contents(base_path('deploy/init-env.sh'));

    foreach ($keys as $key) {
        expect($example)->toMatch("/^{$key}=$/m")
            ->and($init)->toContain("\n{$key}=");
    }

    // The app id, key and secret start EMPTY: set-secret.sh writes them, init-env.sh generates nothing.
    foreach (['REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET'] as $key) {
        expect($init)->toMatch("/^{$key}=$/m");
    }

    // Off by default.
    expect($init)->toMatch('/^BROADCAST_CONNECTION=null$/m')
        ->and((string) file_get_contents(base_path('deploy/set-secret.sh')))->toContain('REVERB_APP_SECRET');
});

it('a Reverb és a közvetítés nem kerül az élő kapcsolók közé', function () {
    expect(array_keys(config('ventpay.live')))->not->toContain('realtime')
        ->and(array_keys(config('ventpay.live')))->not->toContain('reverb')
        ->and(config('broadcasting.default'))->toBe('null');
});
