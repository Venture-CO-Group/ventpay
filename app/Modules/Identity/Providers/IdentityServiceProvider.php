<?php

declare(strict_types=1);

namespace App\Modules\Identity\Providers;

use App\Modules\Identity\Infrastructure\Auth\GuestGuard;
use App\Providers\ModuleServiceProvider;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Auth;

/**
 * Identity module — ventSSO OIDC client, service tokens and role mapping.
 * Stores no password.
 */
final class IdentityServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }

    public function register(): void
    {
        parent::register();

        // Emptying config/auth.php is not enough: LoadConfiguration merges the
        // framework's own auth defaults back over it (guards, providers,
        // passwords), which re-introduces a session guard, an Eloquent user
        // provider and a password broker. Identity is ventSSO's, so they are
        // removed here — at runtime, where it actually holds.
        $this->app['config']->set('auth.defaults.guard', 'ventsso');
        $this->app['config']->set('auth.defaults.passwords', null);
        $this->app['config']->set('auth.guards', ['ventsso' => ['driver' => 'ventsso']]);
        $this->app['config']->set('auth.providers', []);
        $this->app['config']->set('auth.passwords', []);
    }

    public function boot(): void
    {
        parent::boot();

        Auth::extend('ventsso', fn (): Guard => new GuestGuard);
    }
}
