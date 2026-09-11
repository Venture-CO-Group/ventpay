<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Storage;

use App\Modules\Platform\Domain\Contracts\FileStore;
use App\Modules\Platform\Domain\Storage\StoredFile;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Writes to a local disk, under one prefix, while ventVault is not wired up.
 *
 * The prefix is the point: when ventVault arrives, this directory is the list
 * of things to migrate. Files scattered among everything else would make that
 * migration guesswork.
 */
final class NullFileStore implements FileStore
{
    private const PREFIX = 'ventvault-pending/';

    private const DISK = 'local';

    public function __construct(
        private readonly FilesystemFactory $filesystem,
        private readonly LoggerInterface $log,
    ) {}

    public function put(string $path, string $contents): StoredFile
    {
        $target = $this->prefixed($path);

        $this->filesystem->disk(self::DISK)->put($target, $contents);

        $this->log->info('TODO: ventVault — file kept on the local disk.', [
            'path' => $target,
            'bytes' => strlen($contents),
        ]);

        return new StoredFile($target, strlen($contents), self::DISK);
    }

    public function get(string $path): string
    {
        $target = $this->prefixed($path);
        $disk = $this->filesystem->disk(self::DISK);

        if (! $disk->exists($target)) {
            // Not an empty string: an empty archive entry reads as a
            // successful read until someone opens it.
            throw new RuntimeException("No stored file at '{$target}'.");
        }

        return (string) $disk->get($target);
    }

    public function delete(string $path): void
    {
        $this->filesystem->disk(self::DISK)->delete($this->prefixed($path));
    }

    /**
     * The caller's path decides where the bytes land, and a caller-supplied
     * path is never trusted: `..` out of the prefix would put an invoice
     * anywhere on the disk the process can write.
     */
    private function prefixed(string $path): string
    {
        $path = ltrim($path, '/');

        if (str_starts_with($path, self::PREFIX)) {
            $path = substr($path, strlen(self::PREFIX));
        }

        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")) {
            throw new InvalidArgumentException("'{$path}' is not a storable path.");
        }

        return self::PREFIX.$path;
    }
}
