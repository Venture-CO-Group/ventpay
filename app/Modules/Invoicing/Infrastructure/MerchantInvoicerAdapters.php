<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\MerchantInvoicer\InvoicingMerchantNotLive;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantKeyNotForTestWorld;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use SensitiveParameter;

/**
 * The adapter a merchant's own invoicer account is asked through (ADR 0012 8.,
 * Connect V7b) — and the two guards in front of a real one.
 *
 * `ventpay.invoicing.merchant.driver`: `null` (default; no credentials, the
 * whole path runs) or `szamlazz`.
 *
 * LIVE WORLD: the real adapter only with INVOICING_MERCHANT_LIVE — refused at
 * run time, never at boot (the `CONNECT_LIVE` pattern).
 *
 * TEST WORLD (the V7a review's blocker): the key the merchant gave is the
 * consumer's word, and nothing in it says whether it opens a test account or a
 * live one — and a document issued on a live account is real, numbered and
 * reported to the tax authority. So the real adapter issues in the test world
 * ONLY under a key whose SHA-256 the operator has declared a test account's
 * (`INVOICING_MERCHANT_TEST_KEY_FINGERPRINTS`). The provider has no
 * test-mode probe we could ask instead (its Agent API answers the same
 * question the same way on either kind of account), and a flag the consumer
 * sets would be the fox guarding the henhouse.
 *
 * Not final: the flow tests hand every key one scripted invoicer.
 */
class MerchantInvoicerAdapters
{
    public function __construct(
        private readonly SzamlazzHuInvoicer $szamlazz,
        private readonly NullInvoicer $null,
        private readonly TenantContext $tenants,
    ) {}

    /**
     * @throws InvoicingMerchantNotLive
     * @throws MerchantKeyNotForTestWorld
     */
    public function for(#[SensitiveParameter] string $agentKey): Invoicer
    {
        $driver = (string) Config::get('ventpay.invoicing.merchant.driver', 'null');

        return match ($driver) {
            'null' => $this->null,
            'szamlazz' => $this->real($agentKey),
            default => throw new RuntimeException("No merchant invoicer driver named '{$driver}' exists."),
        };
    }

    private function real(#[SensitiveParameter] string $agentKey): Invoicer
    {
        if ($this->tenants->mode()->isLive()) {
            if (Config::get('ventpay.live.invoicing_merchant') !== true) {
                throw InvoicingMerchantNotLive::make();
            }

            return $this->szamlazz->forMerchantKey($agentKey);
        }

        $declared = (array) Config::get('ventpay.invoicing.merchant.test_key_fingerprints', []);
        $fingerprint = hash('sha256', $agentKey);

        foreach ($declared as $known) {
            if (is_string($known) && hash_equals(strtolower($known), $fingerprint)) {
                return $this->szamlazz->forMerchantKey($agentKey);
            }
        }

        throw MerchantKeyNotForTestWorld::make();
    }
}
