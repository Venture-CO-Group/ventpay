<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\MerchantInvoicer\ApiKeyRequired;
use App\Modules\Invoicing\Domain\MerchantInvoicer\InvoicerKeyStorageUnavailable;
use App\Modules\Invoicing\Domain\MerchantInvoicer\InvoicingMerchantNotLive;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerNotConfigured;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerSettings;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicing;
use App\Modules\Invoicing\Domain\MerchantInvoicer\UnknownVatRateCode;
use SensitiveParameter;

/**
 * The merchants' OWN invoicer accounts (ADR 0012 8., Connect V7a), in the
 * bound tenant and world.
 *
 * The caller has already decided the merchant is visible and open (the
 * Payments `Merchants` contract): this contract takes a merchant id it may
 * act on. The agent key goes in and never comes out.
 */
interface MerchantInvoicers
{
    public function view(string $merchantId): MerchantInvoicing;

    /**
     * @param  list<string>  $merchantIds
     * @return array<string, MerchantInvoicing> by merchant id; a merchant without an account is not_configured
     */
    public function views(array $merchantIds): array;

    /**
     * Sets the account up, or changes it. A null key keeps the stored one.
     *
     * @param  string  $merchantCountry  ISO 3166-1 alpha-2, where the VAT rate code must be in force
     *
     * @throws ApiKeyRequired when there is no stored key and none is given
     * @throws InvoicerKeyStorageUnavailable when a key is given and no secrets key is configured
     * @throws UnknownVatRateCode
     */
    public function configure(string $merchantId, string $merchantCountry, MerchantInvoicerSettings $settings, #[SensitiveParameter] ?string $apiKey): MerchantInvoicing;

    /** Deletes the account and its key; nothing to delete is not an error. */
    public function remove(string $merchantId): void;

    /**
     * A connection test with the merchant's key: a query, no document. In
     * the live world the Null driver proves nothing: `not_checked`. A result
     * is written only onto the key that was tested.
     *
     * @throws MerchantInvoicerNotConfigured
     * @throws InvoicingMerchantNotLive in the live world, with a real driver, without INVOICING_MERCHANT_LIVE
     */
    public function test(string $merchantId): MerchantInvoicing;

    /**
     * Offboarding: the merchant reached a final state. Runs inside the
     * caller's transaction; audited with that state (a closed value, never
     * free text).
     *
     * @param  string  $merchantStatus  the merchant's final status (`rejected`, `disconnected`)
     */
    public function forget(string $merchantId, string $merchantStatus): void;

    /**
     * Key rotation (ADR 0012 14. (f)): every key in the bound tenant and world
     * not sealed under the current secrets key is opened (with a previous
     * key) and sealed again under the current one. One that cannot be opened
     * is left exactly as it is and counted.
     *
     * @return array{resealed: int, unreadable: int, unreadable_merchant_ids: list<string>}
     *
     * @throws InvoicerKeyStorageUnavailable when no secrets key is configured
     */
    public function resealKeys(): array;

    /**
     * How many keys in the bound tenant and world are sealed under each
     * secrets-key id (a fingerprint, never a key) — for rotation status and
     * `verify-deployment`.
     *
     * @return array<string, int>
     */
    public function keyIdCounts(): array;

    /**
     * ADR 0014 (HUMAN-QUEUE #155 (a) withdrawn): every key of the bound tenant and world still in the Encrypter's
     * form is opened with the old secrets key and sealed with the KMS. The old form stays (a rollback) unless
     * `$clearLegacy`, which empties it where — and only where — the KMS form opens. One that cannot be opened is
     * left exactly as it is and counted.
     *
     * @return array{migrated: int, cleared: int, unreadable: int, unreadable_merchant_ids: list<string>}
     *
     * @throws InvoicerKeyStorageUnavailable when the KMS has no usable ring
     */
    public function migrateKeysToKms(bool $clearLegacy): array;
}
