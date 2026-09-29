<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

/**
 * Egy lefordított nyelv minden angol kulcsot lefed (tulajdonosi döntés,
 * 2026-09-28).
 *
 * Egy hiányzó kulcs NEM hiba futás közben: a fordító csendben angolra esik
 * vissza, és a magyar hívó egyszer csak angol üzenetet kap. Ez a teszt a
 * keretrendszer angol validációs kulcsaihoz méri a lefordított nyelveket —
 * egy Laravel-frissítés új szabálya így itt bukik, nem a hívónál.
 */
function translation_keys(array $messages, string $prefix = ''): array
{
    $keys = [];

    foreach ($messages as $key => $value) {
        if (in_array($key, ['attributes', 'custom'], true) && $prefix === '') {
            continue;
        }

        $keys = is_array($value)
            ? [...$keys, ...translation_keys($value, $prefix.$key.'.')]
            : [...$keys, $prefix.$key];
    }

    return $keys;
}

it('minden lefordított nyelv a keretrendszer MINDEN validációs kulcsát lefedi', function () {
    $english = translation_keys(require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php'));

    /** @var list<string> $locales */
    $locales = Config::get('ventpay.locales.translated');

    expect($locales)->not->toBeEmpty();

    foreach ($locales as $locale) {
        $translated = translation_keys(require base_path("lang/{$locale}/validation.php"));

        expect(array_values(array_diff($english, $translated)))->toBe([], "A(z) {$locale} fordításból hiányzó kulcsok.")
            ->and(array_values(array_diff($translated, $english)))->toBe([], "A(z) {$locale} fordításban felesleges kulcsok.");
    }
});

it('minden lefordított üzenet PONTOSAN az angol helyőrzőit viszi — egy elveszett :max nyers szöveget adna', function () {
    $english = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
    $placeholders = function (string $message): array {
        preg_match_all('/:[a-z_]+/', $message, $found);
        $names = array_values(array_unique($found[0]));
        sort($names);

        return $names;
    };

    /** @var list<string> $locales */
    $locales = Config::get('ventpay.locales.translated');

    foreach ($locales as $locale) {
        $translated = require base_path("lang/{$locale}/validation.php");
        $mismatched = [];

        foreach (translation_keys($english) as $key) {
            $source = data_get($english, $key);
            $target = data_get($translated, $key);

            if (is_string($source) && is_string($target) && $placeholders($source) !== $placeholders($target)) {
                $mismatched[] = $key;
            }
        }

        expect($mismatched)->toBe([], "A(z) {$locale} fordításban eltérő helyőrzők.");
    }
});

it('minden lefordított nyelv a támogatottak között van', function () {
    expect(array_diff(Config::get('ventpay.locales.translated'), Config::get('ventpay.locales.supported')))->toBe([]);
});
