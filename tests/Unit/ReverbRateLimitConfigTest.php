<?php

declare(strict_types=1);

function reverb_rate_limiting_with(?string $value): bool
{
    $name = 'REVERB_APP_RATE_LIMITING_ENABLED';
    $saved = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];

    if ($value === null) {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    } else {
        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv("{$name}={$value}");
    }

    try {
        $config = require dirname(__DIR__, 2).'/config/reverb.php';

        return $config['apps']['apps'][0]['rate_limiting']['enabled'];
    } finally {
        [$env, $server, $put] = $saved;
        if ($env === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        if ($server === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
        putenv($put === false ? $name : "{$name}={$put}");
    }
}

it('keeps the Reverb rate limit on unless the value is an explicit false', function (?string $value, bool $enabled) {
    expect(reverb_rate_limiting_with($value))->toBe($enabled);
})->with([
    'unset' => [null, true],
    'true' => ['true', true],
    'a typo' => ['ture', true],
    'a stray word' => ['enabled', true],
    'false' => ['false', false],
    'zero' => ['0', false],
]);
