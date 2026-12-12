<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

/**
 * What a merchant's invoicer is set up with, the key apart (ADR 0012 8.).
 *
 * `defaultVatRateCode` is a KIND from the ventPay tax-rate table
 * (`standard`, `reduced`, …), not a percentage — the rate itself comes from the
 * table on the day of supply (11th prohibition).
 */
final readonly class MerchantInvoicerSettings
{
    public function __construct(
        public string $language,
        public bool $sendEmail,
        public ?string $invoicePrefix,
        public ?string $blockName,
        public MerchantVatStatus $vatStatus,
        public ?string $defaultVatRateCode,
    ) {}

    /**
     * @return array{language: string, send_email: bool, invoice_prefix: ?string, block_name: ?string}
     */
    public function settingsArray(): array
    {
        return [
            'language' => $this->language,
            'send_email' => $this->sendEmail,
            'invoice_prefix' => $this->invoicePrefix,
            'block_name' => $this->blockName,
        ];
    }
}
