<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

use Carbon\CarbonImmutable;

/** A queued or finished export of a list, as its owner may see it. */
final readonly class AdminExport
{
    /** @param array<string, string> $params */
    public function __construct(
        public string $id,
        public string $adminSubject,
        public ListKind $kind,
        public string $format,
        public array $params,
        public string $locale,
        public string $status,
        public ?int $rowCount,
        public ?string $path,
        public ?CarbonImmutable $expiresAt,
    ) {}

    public function isDownloadable(CarbonImmutable $now): bool
    {
        return $this->status === 'ready' && $this->path !== null
            && $this->expiresAt !== null && $this->expiresAt->greaterThan($now);
    }
}
