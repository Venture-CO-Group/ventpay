<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\ModuleRegistry;
use Illuminate\Support\ServiceProvider;
use LogicException;

/**
 * Base provider for the seventeen ventPay modules.
 *
 * A module publishes capabilities to the rest of the application only through
 * the interfaces it lists in contractBindings() — never through its Application
 * or Infrastructure namespaces. Migrations stay in the central
 * database/migrations directory so the contract tests can see every column.
 */
abstract class ModuleServiceProvider extends ServiceProvider
{
    /**
     * Domain/Contracts interface => implementation, bound as scoped instances.
     *
     * Scoped, not singleton: a queue worker resets scoped bindings between
     * jobs, so per-request state cannot ride from one job into the next.
     *
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }

    public function register(): void
    {
        foreach ($this->contractBindings() as $abstract => $concrete) {
            $this->app->scoped($abstract, $concrete);
        }
    }

    public function boot(): void
    {
        $this->app->make(ModuleRegistry::class)->register($this->moduleName());
    }

    /**
     * The module name, derived from the provider's namespace.
     */
    final public function moduleName(): string
    {
        // An anonymous subclass inherits the parent's namespace in its name, so
        // the whole shape has to match — a prefix check would accept garbage.
        if (preg_match('/^App\\\\Modules\\\\([A-Za-z]+)\\\\Providers\\\\[A-Za-z]+$/', static::class, $matches) !== 1) {
            throw new LogicException(static::class.' does not live in App\\Modules\\<Module>\\Providers.');
        }

        return $matches[1];
    }
}
