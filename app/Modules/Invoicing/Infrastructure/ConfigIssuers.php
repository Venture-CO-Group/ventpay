<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Issuers;
use App\Modules\Invoicing\Domain\Issuing\Issuer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;

/**
 * Issuers from config/issuers/<key>.php.
 */
final class ConfigIssuers implements Issuers
{
    public function __construct(
        private readonly Config $config,
        private readonly TenantContext $tenants,
    ) {}

    public function forTenant(string $tenantId): Issuer
    {
        /** @var array<string, string> $map */
        $map = (array) $this->config->get('ventpay.invoicing.tenant_issuers', []);

        return $this->issuer($map[$tenantId] ?? (string) $this->config->get('ventpay.invoicing.default_issuer'));
    }

    public function current(): Issuer
    {
        return $this->forTenant($this->tenants->id());
    }

    private function issuer(string $key): Issuer
    {
        $facts = $this->config->get('issuers.'.$key);

        if (preg_match('/^[a-z0-9-]+$/', $key) !== 1 || ! is_array($facts) || ! is_string($facts['name'] ?? null)) {
            throw new InvalidArgumentException("No issuer '{$key}' is configured (config/issuers/{$key}.php).");
        }

        $text = static fn (mixed $v): ?string => is_string($v) ? $v : null;
        $address = is_array($facts['address'] ?? null) ? $facts['address'] : [];

        return new Issuer(
            key: $key,
            name: $facts['name'],
            address: [
                'postal_code' => $text($address['postal_code'] ?? null),
                'city' => $text($address['city'] ?? null),
                'street' => $text($address['street'] ?? null),
                'country' => $text($address['country'] ?? null),
            ],
            taxNumber: $text($facts['tax_number'] ?? null),
            euVatNumber: $text($facts['eu_vat_number'] ?? null),
            companyRegistrationNumber: $text($facts['company_registration_number'] ?? null),
            bankAccount: $text($facts['bank_account'] ?? null),
        );
    }
}
