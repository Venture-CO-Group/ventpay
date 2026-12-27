<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting\Export;

use Carbon\CarbonImmutable;

/** A queued or finished report file (an accounting report or a currency statement), as its owner may see it. */
final readonly class ReportExport
{
    public function __construct(
        public string $id,
        public string $adminSubject,
        public int $year,
        public int $month,
        public ReportFormat $format,
        public string $locale,
        public string $status,
        public ?string $path,
        public ?CarbonImmutable $expiresAt,
        public CarbonImmutable $createdAt,
        /** A per-currency statement (M7.11) names its currency; the accounting report does not. */
        public ?string $currency = null,
    ) {}

    public function isDownloadable(CarbonImmutable $now): bool
    {
        return $this->status === 'ready' && $this->path !== null
            && $this->expiresAt !== null && $this->expiresAt->greaterThan($now);
    }

    public function periodLabel(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }
}
