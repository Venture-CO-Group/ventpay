<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Storage\StoredFile;

/**
 * Storing a file — which belongs to ventVault.
 *
 * Invoice PDFs have an eight-year retention, so where they live is not an
 * implementation detail. Until ventVault is wired up they sit on a local disk
 * under a prefix that says so.
 */
interface FileStore
{
    /**
     * @param  bool  $overwrite  replacing a stored file is deliberate, never a default
     */
    public function put(string $path, string $contents, bool $overwrite = false): StoredFile;

    public function get(string $path): string;

    public function delete(string $path): void;
}
