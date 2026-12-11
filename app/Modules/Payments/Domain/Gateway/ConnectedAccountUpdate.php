<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * The contact and display fields the platform may still change on an account
 * whose requirements the provider collects (ADR 0012, PATCH /merchants). Null
 * means "leave as it is".
 */
final readonly class ConnectedAccountUpdate
{
    public function __construct(
        public string $accountReference,
        public ?string $displayName,
        public ?string $email,
        public ?string $phone,
        public ?string $url,
        public bool $clearUrl,
        public string $idempotencyKey,
    ) {}
}
