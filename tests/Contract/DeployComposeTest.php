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
