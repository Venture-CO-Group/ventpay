<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * What the browser needs to open the provider's embedded surfaces: which of
 * the provider's components to load, the session secret, and the public key
 * that goes with it. Payments packs it into the opaque `client_bootstrap`
 * (ADR 0012 5., #149 A) — the pieces never reach `/v1` one by one.
 *
 * The secret is a bearer credential for the merchant's account: never logged,
 * never stored, never put in an exception message.
 */
final readonly class AccountSessionResult
{
    public function __construct(
        public string $component,
        #[SensitiveParameter] public string $secret,
        public ?string $publicKey,
        public Carbon $expiresAt,
    ) {}
}
