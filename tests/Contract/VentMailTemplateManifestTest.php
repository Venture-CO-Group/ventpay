<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\NotificationCatalogue;

/*
 * `docs/integration/ventmail-templates.json` is the list of ventMail stored
 * templates ventPay sends, with the variables each takes — what ventMail's
 * template set is built from. A template key in the code that is not here is a
 * template nobody knows to store, and a mail that ventMail refuses.
 */
function ventmail_manifest(): array
{
    $path = base_path('docs/integration/ventmail-templates.json');

    expect(is_file($path))->toBeTrue();

    /** @var array{templates: list<array{key: string, variables: array<string, string>}>} $manifest */
    $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    return $manifest;
}

/**
 * @return array<string, list<string>> key => variable names
 */
function ventmail_manifest_variables(): array
{
    $out = [];

    foreach (ventmail_manifest()['templates'] as $template) {
        $out[$template['key']] = array_keys($template['variables']);
    }

    return $out;
}

it('minden notification-sablonkulcs és az operátori riasztás kulcsa a manifestben van', function () {
    $listed = ventmail_manifest_variables();
    $used = array_map(fn ($n) => $n->template, app(NotificationCatalogue::class)->all());
    $used[] = (string) config('ventpay.alerts.template');

    expect($used)->not->toBeEmpty();

    foreach ($used as $key) {
        expect($listed)->toHaveKey($key);
    }
});

it('a kódban literálként szereplő sablonkulcsok mind a manifestben vannak', function () {
    $listed = array_keys(ventmail_manifest_variables());
    $found = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $code = (string) file_get_contents($file->getPathname());

        // `template: '…'`, `'template' => '…'`, `const TEMPLATE = '…'`
        if (preg_match_all("/(?:template:|'template'\\s*=>|const\\s+TEMPLATE\\s*=)\\s*'([a-z0-9][a-z0-9._-]*)'/i", $code, $m) > 0) {
            array_push($found, ...$m[1]);
        }
    }

    // Config defaults too: the alert template is named there.
    $config = (string) file_get_contents(config_path('ventpay.php'));
    if (preg_match_all("/'template'\\s*=>\\s*'([a-z0-9][a-z0-9._-]*)'/i", $config, $m) > 0) {
        array_push($found, ...$m[1]);
    }

    expect($found)->not->toBeEmpty();

    foreach (array_unique($found) as $key) {
        expect($listed)->toContain($key);
    }
});

it('a manifest változói pontosan a küldött változók — értesítésnél a payload kulcsai', function () {
    $listed = ventmail_manifest_variables();

    foreach (app(NotificationCatalogue::class)->all() as $n) {
        expect($listed[$n->template])->toEqualCanonicalizing(array_keys($n->sample));
    }
});

it('az operátori riasztás manifest-változói a SendOperatorAlert `v:*` mezői', function () {
    $code = (string) file_get_contents(app_path('Modules/Platform/Application/Alerts/SendOperatorAlert.php'));
    preg_match_all("/'v:([a-z_]+)'/", $code, $m);

    expect(ventmail_manifest_variables()[(string) config('ventpay.alerts.template')])
        ->toEqualCanonicalizing($m[1]);
});

it('a manifest kulcsai a ventMail névszabályán belül vannak, és nincs köztük duplikátum', function () {
    $keys = array_map(fn ($t) => $t['key'], ventmail_manifest()['templates']);

    expect($keys)->toBe(array_values(array_unique($keys)));

    foreach ($keys as $key) {
        expect($key)->toMatch('/^[a-z0-9][a-z0-9._-]*$/')->and(strlen($key))->toBeLessThanOrEqual(128);
    }
});
