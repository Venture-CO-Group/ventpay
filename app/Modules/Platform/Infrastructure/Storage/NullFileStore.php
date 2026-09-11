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

    public function put(string $path, string $contents, bool $overwrite = false): StoredFile
    {
        $target = $this->prefixed($path);
        $disk = $this->filesystem->disk(self::DISK);

        if (! $overwrite && $disk->exists($target)) {
            // An invoice PDF has an eight-year retention. Overwriting one
            // silently and reporting success is how an archive quietly stops
            // being an archive. Not atomic — two concurrent writers both see
            // "not there" — so uniqueness has to rest on a database index,
            // never on this check.
            throw new RuntimeException("A file already exists at '{$target}'; pass overwrite to replace it.");
        }

        // The local disk is configured with `throw => false`, so a full
        // volume, a read-only mount or a missing permission comes back as
        // `false` rather than an exception — and a caller that ignores it
        // reports an eight-year invoice as archived while nothing was
        // written. Checking the return value is the whole difference.
        if ($disk->put($target, $contents, ['visibility' => 'private']) !== true) {
            throw new RuntimeException('Could not store the file at '.basename($target).'.');
        }

        // The full path in the log context is deliberate: this line exists so
        // the pending-migration set can be reconstructed from logs alone. If
        // a path ever carries a customer identifier, this is the line to
        // revisit.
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
            throw new RuntimeException('No stored file at '.basename($target).'.');
        }

        $bytes = $disk->get($target);

        if ($bytes === null) {
            // exists() only rules out "not there". A permission change, a
            // file removed between the two calls or an I/O error also returns
            // null here, and `(string) null` would hand back an empty
            // document as though it were the invoice.
            throw new RuntimeException('Could not read the stored file at '.basename($target).'.');
        }

        return $bytes;
    }

    public function delete(string $path): void
    {
        $target = $this->prefixed($path);

        // A deletion that quietly did nothing is the failure mode a GDPR
        // erasure cannot afford.
        if ($this->filesystem->disk(self::DISK)->delete($target) !== true) {
            throw new RuntimeException('Could not delete the stored file at '.basename($target).'.');
        }
    }

    /**
     * The caller's path decides where the bytes land, and a caller-supplied
     * path is never trusted: `..` out of the prefix would put an invoice
     * anywhere on the disk the process can write.
     *
     * A path that already carries the prefix is accepted as-is, so a
     * StoredFile::$path can be handed straight back to get() or delete().
     * That also means put('x') and put('ventvault-pending/x') are the same
     * file.
     */
    private function prefixed(string $path): string
    {
        $path = ltrim($path, '/');

        if (str_starts_with($path, self::PREFIX)) {
            $path = substr($path, strlen(self::PREFIX));
        }

        // Segment by segment, not str_contains: a file legitimately called
        // `2026..2027.pdf` is not an escape attempt, and refusing it would
        // stop an archive run for no reason.
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '~')) {
            // Backslash and a leading tilde mean nothing on POSIX and land as
            // literal filenames — but they are separators or a home
            // reference on other backends, and this prefix has to hold
            // wherever the store is pointed next.
            throw new InvalidArgumentException('That is not a storable path.');
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..' || $segment === '.' || $segment === '') {
                throw new InvalidArgumentException("'{$path}' is not a storable path.");
            }
        }

        return self::PREFIX.$path;
    }
}
