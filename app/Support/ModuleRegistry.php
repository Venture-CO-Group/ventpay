<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The list of modules that actually booted in this process.
 *
 * Diagnostics and the admin module read it; it holds no business state and
 * never decides anything. Each ModuleServiceProvider registers itself on boot.
 */
final class ModuleRegistry
{
    /** @var list<string> */
    private array $modules = [];

    public function register(string $module): void
    {
        if (! in_array($module, $this->modules, true)) {
            $this->modules[] = $module;
        }
    }

    public function has(string $module): bool
    {
        return in_array($module, $this->modules, true);
    }

    /** @return list<string> */
    public function all(): array
    {
        return $this->modules;
    }
}
