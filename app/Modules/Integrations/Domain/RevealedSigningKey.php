<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

/**
 * The one-time answer to `RevealKey` (ADR 0003 §2 step 6): the key itself,
 * alongside the setup as it stands afterwards.
 *
 * Deliberately NOT part of `IntegrationSetup` — that value object is read
 * back on every later request (the setup's own GET, the idempotency store's
 * replay guard, Inertia's shared props), and the key must never be inside
 * anything that could be. This travels exactly once, straight from
 * `RevealKey` to the controller's direct JSON response, and nowhere else
 * holds a reference to it.
 */
final readonly class RevealedSigningKey
{
    public function __construct(
        public string $key,
        public IntegrationSetup $setup,
    ) {}
}
