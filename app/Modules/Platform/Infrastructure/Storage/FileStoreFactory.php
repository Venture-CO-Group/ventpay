<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Storage;

use App\Modules\Platform\Domain\Contracts\FileStore;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use RuntimeException;

final class FileStoreFactory
{
    public function __construct(private readonly Container $container) {}

    public function make(?string $driver = null): FileStore
    {
        $driver ??= (string) Config::get('ventpay.files.driver', 'null');

        LiveSwitch::guard($driver, 'ventpay.family.ventvault_enabled', 'VENTVAULT_ENABLED');

        return match ($driver) {
            'null' => $this->container->make(NullFileStore::class),
            default => throw new RuntimeException("No file store named '{$driver}' exists yet — ventVault is not wired up."),
        };
    }
}
