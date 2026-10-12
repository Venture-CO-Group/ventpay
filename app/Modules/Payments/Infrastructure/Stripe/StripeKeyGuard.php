<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use RuntimeException;

/**
 * What a Stripe secret key's prefix says about the money behind it.
 *
 * Stripe keys carry their mode in the prefix: `sk_test_` / `rk_test_` reach a
 * test-mode account where no real money moves; `sk_live_` / `rk_live_` reach
 * real money. Test mode (`PAYMENTS_LIVE=false`) may therefore run the Stripe
 * adapter with a test key — and must never start with a live one: that is
 * refused at boot, so a deploy's preflight fails and the serving release keeps
 * serving. Stripe's own concern, kept in the Stripe adapter; the domain does
 * not know key prefixes exist.
 */
final class StripeKeyGuard
{
    /** @return 'live'|'test'|null  null: no key, or a shape Stripe does not issue as a secret */
    public static function modeOf(string $secret): ?string
    {
        return match (true) {
            preg_match('/^(sk|rk)_live_[A-Za-z0-9]+/', $secret) === 1 => 'live',
            preg_match('/^(sk|rk)_test_[A-Za-z0-9]+/', $secret) === 1 => 'test',
            default => null,
        };
    }

    public static function isTestKey(string $secret): bool
    {
        return self::modeOf($secret) === 'test';
    }

    /**
     * @throws RuntimeException never naming the key
     */
    public static function assertBootable(bool $live, string $secret): void
    {
        if (! $live && self::modeOf($secret) === 'live') {
            throw new RuntimeException(
                'A live Stripe key is configured while PAYMENTS_LIVE=false. Test mode accepts only '
                .'sk_test_/rk_test_ keys; a live key moves real money, and switching to live is a '
                .'human decision (docs/elesitesi-lepesek.md). Refusing to boot.'
            );
        }
    }
}
