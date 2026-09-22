<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\DevTools\DevTools;

it('futásidőben nincs lokális guard, provider vagy jelszó-broker', function () {
    // Not the file's text: the framework merges its own auth defaults back over
    // config/auth.php, so only the runtime value proves anything.
    expect(config('auth.guards'))->toBe(['ventsso' => ['driver' => 'ventsso']])
        ->and(config('auth.providers'))->toBe([])
        ->and(config('auth.passwords'))->toBe([])
        ->and(config('auth.defaults.guard'))->toBe('ventsso')
        ->and(config('auth.defaults.passwords'))->toBeNull();
});

it('a session guard nem oldható fel', function () {
    expect(fn () => Auth::guard('web'))->toThrow(InvalidArgumentException::class);
});

it('a default guard vendég, nem hibázik és nem hitelesít', function () {
    expect(Auth::check())->toBeFalse()
        ->and(Auth::guest())->toBeTrue()
        ->and(Auth::user())->toBeNull()
        ->and(Auth::id())->toBeNull()
        ->and(Auth::validate(['email' => 'a@b.c', 'password' => 'secret']))->toBeFalse();
});

it('nincs User modell és nincs jelszó-kezelő osztály', function () {
    expect(class_exists('App\Models\User'))->toBeFalse()
        ->and(is_dir(base_path('app/Models')))->toBeFalse();
});

it('nincs login vagy jelszó-visszaállító route', function () {
    $names = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route): ?string => $route->getName())
        ->filter()
        ->all();

    foreach ($names as $name) {
        expect($name)->not->toStartWith('login')
            ->and($name)->not->toStartWith('password.')
            ->and($name)->not->toStartWith('register');
    }
});

it('nincs fájlkiszolgáló vagy feltöltő route — a fájl ventVault dolga', function () {
    $offenders = collect(Route::getRoutes()->getRoutes())
        ->filter(function ($route): bool {
            $uri = $route->uri();

            return str_starts_with($uri, 'storage/')
                || str_contains($uri, 'upload')
                || str_contains((string) $route->getName(), 'upload');
        })
        ->map(fn ($route): string => implode('|', $route->methods()).' '.$route->uri())
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});

it('a Horizon műszerfal nem nyitható meg jogosultság nélkül', function () {
    expect(Gate::allows('viewHorizon'))->toBeFalse()
        ->and(Gate::allows('viewHorizon', [null]))->toBeFalse();
});

it('az Inertia SSR nincs bekapcsolva', function () {
    // Ugyanaz a kockázat, mint a devtools-nál, csak egy HIÁNYZÓ kulcson át
    // érkezik: a csomag `config('inertia.ssr.enabled', true)`-t olvas, tehát
    // ha a publikált config nem mondja ki, az SSR BE van kapcsolva.
    //
    // Élesben tétlen (nincs SSR bundle). Fejlesztésben nem: futó `npm run
    // dev` mellett létezik a `public/hot`, a forró ág KIHAGYJA a
    // bundle-ellenőrzést, és a TELJES page payload — minden bevételi szám és
    // a bejelentkezett alany, neve, e-mailje — kimegy arra a címre, ami abban
    // a fájlban áll.
    expect(config('inertia.ssr.enabled'))->toBeFalse();
});

it('az Inertia DevTools nincs bekapcsolva', function () {
    // Its default is "on in local", and it writes page props and request
    // headers to disk, then serves them over HTTP.
    expect(config('inertia.devtools.enabled'))->toBeFalse()
        ->and(DevTools::enabled())->toBeFalse();
});
