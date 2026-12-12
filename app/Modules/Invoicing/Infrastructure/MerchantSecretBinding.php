<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

/**
 * What a sealed merchant secret is bound to (ADR 0012 8., 14. (f)): the
 * purpose, the tenant, the world and the merchant. Opening it under any other
 * binding is refused — a ciphertext copied onto another row reads as nothing.
 */
final readonly class MerchantSecretBinding
{
    public const AGENT_KEY = 'merchant_invoicer:agent_key';

    public function __construct(
        public string $purpose,
        public string $tenantId,
        public bool $livemode,
        public string $merchantId,
    ) {}

    public static function agentKey(string $tenantId, bool $livemode, string $merchantId): self
    {
        return new self(self::AGENT_KEY, $tenantId, $livemode, $merchantId);
    }
}
