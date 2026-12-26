<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Facades\Config;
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
     * The two slots (ADR 0004 §9): `STRIPE_SECRET` is the test world's and
     * takes only a test key — always, whatever the switch says; a live key
     * goes in `STRIPE_LIVE_SECRET`, and only once PAYMENTS_LIVE is on.
     *
     * @throws RuntimeException never naming the key
     */
    public static function assertBootable(bool $live, string $testSlot, string $liveSlot = ''): void
    {
        if (self::modeOf($testSlot) === 'live') {
            throw new RuntimeException(
                'A live Stripe key is configured in the test slot (STRIPE_SECRET). Live keys go in '
                .'STRIPE_LIVE_SECRET, and only with PAYMENTS_LIVE=true; switching to live is a human '
                .'decision (docs/elesitesi-lepesek.md). Refusing to boot.'
            );
        }

        if ($liveSlot === '') {
            return;
        }

        if (! $live) {
            throw new RuntimeException(
                'A live Stripe key (STRIPE_LIVE_SECRET) is configured while PAYMENTS_LIVE=false. A live '
                .'key moves real money, and switching to live is a human decision '
                .'(docs/elesitesi-lepesek.md). Refusing to boot.'
            );
        }

        if (self::modeOf($liveSlot) !== 'live') {
            throw new RuntimeException(
                'STRIPE_LIVE_SECRET does not hold a live key (sk_live_/rk_live_). Refusing to boot: a '
                .'test key in the live slot would label test charges as real money.'
            );
        }
    }

    /**
     * The key for one world, checked against it on every call — not only at
     * boot (ADR 0004 §9): a slot read for the wrong world is refused here.
     *
     * @throws RuntimeException never naming the key
     */
    public static function secretFor(Mode $mode): string
    {
        $slot = $mode->isLive() ? 'STRIPE_LIVE_SECRET' : 'STRIPE_SECRET';
        $secret = (string) Config::get($mode->isLive() ? 'ventpay.payments.stripe.live_secret' : 'ventpay.payments.stripe.secret', '');

        if ($secret === '') {
            throw new RuntimeException(
                "No Stripe key is configured for the {$mode->value} world ({$slot}). It comes from the "
                .'environment and nowhere else (HUMAN-QUEUE #2).'
            );
        }

        return self::assertWorld($mode, $secret, $slot);
    }

    /**
     * The per-call world check on a key from ANY source — the environment's or
     * a stored one (ADR 0014 7.): the key is refused unless it is a key of the
     * world it is read for, and a live key unless PAYMENTS_LIVE is on.
     *
     * @throws RuntimeException never naming the key
     */
    public static function assertWorld(Mode $mode, string $secret, string $slot = 'the stored key'): string
    {
        if ($mode->isLive() && Config::get('ventpay.live.payments') !== true) {
            throw new RuntimeException('The live Stripe key is not used while PAYMENTS_LIVE=false.');
        }

        if (self::modeOf($secret) !== $mode->value) {
            throw new RuntimeException(
                "The key in {$slot} is not a {$mode->value} key. Refusing to call: a key read for the "
                .'wrong world is how a live account gets charged.'
            );
        }

        return $secret;
    }
}
