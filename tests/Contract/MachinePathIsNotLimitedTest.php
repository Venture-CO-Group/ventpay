<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * D14 (ADR 0005, 4. nyitott kérdés): a szerepkör-limit és a step-up az admin
 * felület EMBERI műveleteire vonatkozik. A `/v1` gépi visszatérítéseit a
 * szolgáltatás-kliens scope-ja és az idempotencia védi — ha a limit
 * beszivárogna a Domain-ba vagy az API rétegbe, egy gép hirtelen emberi
 * limitbe ütközne (vagy rosszabb: egy ember limitje a gépet is korlátozná).
 */
it('a limit és a step-up csak az Admin modulból hívható — a Domain és az API nem ismeri', function () {
    $forbidden = ['RoleLimits', 'AuthorizeSensitiveOperation', 'StepUpVerifier', 'SensitiveOperation'];
    $offenders = [];

    foreach ((new Finder)->files()->in(base_path('app/Modules'))->name('*.php') as $file) {
        $path = str_replace(base_path('app/Modules/'), '', $file->getPathname());
        $module = explode('/', $path)[0];

        // Ahol a szerződések élnek, és ahol az emberi művelet fut.
        if (in_array($module, ['Admin', 'Identity', 'Platform'], true)) {
            continue;
        }

        foreach ($forbidden as $name) {
            if (str_contains($file->getContents(), $name)) {
                $offenders[] = "{$path} mentions {$name}";
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a /v1 útvonalfájl nem hivatkozik limitre és step-upra', function () {
    $routes = (string) file_get_contents(base_path('routes/api.php'));

    expect($routes)->not->toContain('RoleLimits')->not->toContain('step_up')->not->toContain('AuthorizeSensitiveOperation');
});

it('a Platform és az Identity Http rétege sem köt limitet a gépi middleware-ekre', function () {
    foreach (['app/Modules/Platform/Http', 'app/Modules/Identity/Http'] as $dir) {
        foreach ((new Finder)->files()->in(base_path($dir))->name('*.php') as $file) {
            expect($file->getContents())->not->toContain('RoleLimits');
        }
    }
});
