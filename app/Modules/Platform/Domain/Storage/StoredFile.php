<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Storage;

final readonly class StoredFile
{
    public function __construct(
        public string $path,
        public int $size,
        public string $disk,
    ) {}
}
