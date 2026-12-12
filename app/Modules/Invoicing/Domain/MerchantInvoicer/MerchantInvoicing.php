<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use Carbon\CarbonImmutable;

/**
 * A merchant's invoicer as anybody outside may see it: the state, and the
 * key's last four characters. Never the key.
 */
final readonly class MerchantInvoicing
{
    public function __construct(
        public MerchantInvoicerStatus $status,
        public ?string $keyHint,
        public ?CarbonImmutable $keySetAt,
        public ?CarbonImmutable $lastTestedAt,
        public ?CarbonImmutable $lastSuccessAt,
        public ?MerchantInvoicerErrorCode $lastErrorCode,
    ) {}

    public static function notConfigured(): self
    {
        return new self(MerchantInvoicerStatus::NotConfigured, null, null, null, null, null);
    }

    /**
     * The `/v1` `MerchantInvoicing` block.
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'last_success_at' => $this->lastSuccessAt?->toIso8601ZuluString(),
            'last_error_code' => $this->lastErrorCode?->value,
            'key_set_at' => $this->keySetAt?->toIso8601ZuluString(),
            'key_hint' => $this->keyHint === null ? null : '••••'.$this->keyHint,
            'last_tested_at' => $this->lastTestedAt?->toIso8601ZuluString(),
        ];
    }
}
