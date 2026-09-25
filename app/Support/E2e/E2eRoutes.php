<?php

declare(strict_types=1);

namespace App\Support\E2e;

/**
 * Whether the end-to-end login route exists (owner's decision, 2026-09-24).
 *
 * The browser tests need an admin session without ventSSO. The door for that
 * is registered only when BOTH hold: the application runs in `testing`, AND
 * the e2e switch is exactly `true`. Either alone is not enough — a staging box
 * with APP_ENV=testing by mistake, or a copied VENTPAY_E2E line in production,
 * must not open it. In production the route does not exist at all; it is not
 * merely refused.
 */
final class E2eRoutes
{
    public static function shouldRegister(string $environment, mixed $enabled): bool
    {
        return $environment === 'testing' && $enabled === true;
    }
}
