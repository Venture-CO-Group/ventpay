<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Elavon;

use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Which Elavon credential and host a world uses — and why a mistake here
 * cannot reach real money.
 *
 * An Elavon key carries no mode in its shape (Stripe's `sk_live_` has no
 * counterpart), so the SLOT decides the world: the sandbox slot calls only a
 * sandbox host, the production slot only a production host, both from closed
 * lists. A production credential pasted into the sandbox slot therefore
 * reaches the sandbox host, where it is refused — never real money.
 * Registration additionally asks the provider (`GET /merchants` → `isDemo`)
 * and refuses an account whose demo flag disagrees with the slot.
 *
 * The secret never leaves this class except into the Authorization header,
 * and no message here names it.
 */
final class ElavonCredentials
{
    /**
     * The hosts NovoPayment's integration notes name for each world (2026-11-03):
     * SANDBOX (UAT) `uat.api.converge.eu.elavonaws.com`, PRODUCTION
     * `api.eu.convergepay.com`. The earlier non-EU sandbox host is not the EU
     * merchants' sandbox and is no longer on the list.
     */
    public const SANDBOX_HOSTS = ['uat.api.converge.eu.elavonaws.com'];

    public const LIVE_HOSTS = ['api.eu.convergepay.com', 'api.eu.elavonpayments.com'];

    /**
     * The hosted card page's hosts, per world — closed lists, as the API hosts
     * are. VERIFY IN SANDBOX (HUMAN-QUEUE #142 a): NovoPayment's notes name the
     * API hosts only; a page elsewhere needs a change here, not an env value.
     */
    public const HOSTED_SANDBOX_HOSTS = ['uat.hpp.converge.eu.elavonaws.com'];

    public const HOSTED_LIVE_HOSTS = ['hpp.eu.convergepay.com', 'hpp.eu.elavonpayments.com'];

    /**
     * @return array{alias: string, secret: string, base: string}
     *
     * @throws RuntimeException never naming the secret
     */
    public static function for(Mode $mode): array
    {
        $live = $mode->isLive();

        if ($live && Config::get('ventpay.live.payments') !== true) {
            throw new RuntimeException('The Elavon production credential is not used while PAYMENTS_LIVE=false.');
        }

        $alias = (string) Config::get($live ? 'ventpay.payments.elavon.live_merchant_alias' : 'ventpay.payments.elavon.merchant_alias', '');
        $secret = (string) Config::get($live ? 'ventpay.payments.elavon.live_secret_key' : 'ventpay.payments.elavon.secret_key', '');

        if ($alias === '' || $secret === '') {
            $slot = $live ? 'ELAVON_LIVE_MERCHANT_ALIAS / ELAVON_LIVE_SECRET_KEY' : 'ELAVON_MERCHANT_ALIAS / ELAVON_SECRET_KEY';

            throw new RuntimeException("No Elavon credential is configured for the {$mode->value} world ({$slot}).");
        }

        return ['alias' => $alias, 'secret' => $secret, 'base' => self::baseUrl($mode)];
    }

    /**
     * The world's API base URL, held to that world's closed host list.
     *
     * @throws RuntimeException
     */
    public static function baseUrl(Mode $mode): string
    {
        $url = rtrim((string) Config::get($mode->isLive() ? 'ventpay.payments.elavon.live_base_url' : 'ventpay.payments.elavon.sandbox_base_url', ''), '/');
        $host = parse_url($url, PHP_URL_HOST);
        $allowed = $mode->isLive() ? self::LIVE_HOSTS : self::SANDBOX_HOSTS;

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! is_string($host) || ! in_array($host, $allowed, true)) {
            // By host, from a closed list — never a substring: a sandbox slot
            // pointed at a production host is how a "test" charge takes money.
            throw new RuntimeException(
                "The Elavon {$mode->value} base URL is not one of that world's hosts (".implode(', ', $allowed).').'
            );
        }

        return $url;
    }

    /**
     * Elavon's hosted card page as the API answered it — only on one of its
     * world's hosts (`HOSTED_SANDBOX_HOSTS` / `HOSTED_LIVE_HOSTS`, which the
     * optional `ventpay.payments.elavon.hosted_hosts` can only narrow), over
     * https, with no credentials, port or control character in it; in the
     * production world never a sandbox or UAT host besides. Null: not a page
     * a customer may be sent to.
     */
    public static function hostedPage(mixed $url, Mode $mode): ?string
    {
        if (! is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $world = $mode->isLive() ? self::HOSTED_LIVE_HOSTS : self::HOSTED_SANDBOX_HOSTS;
        $narrowed = array_values(array_filter(array_map(
            fn (string $h): string => strtolower(trim($h)),
            explode(',', (string) Config::get('ventpay.payments.elavon.hosted_hosts', '')),
        )));
        $allowed = $narrowed === [] ? $world : array_values(array_intersect($world, $narrowed));

        if ($host === '' || ! in_array($host, $allowed, true)) {
            return null;
        }

        if ($mode->isLive() && preg_match('/(^|[.-])(sandbox|uat|test|cert|demo)([.-]|$)/', $host) === 1) {
            return null;
        }

        return $url;
    }

    public static function configuredForTestMode(): bool
    {
        try {
            self::for(Mode::Test);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * @throws RuntimeException never naming a credential
     */
    public static function assertBootable(bool $live): void
    {
        $production = (string) Config::get('ventpay.payments.elavon.live_merchant_alias', '').(string) Config::get('ventpay.payments.elavon.live_secret_key', '');

        if ($production !== '' && ! $live) {
            throw new RuntimeException(
                'An Elavon production credential (ELAVON_LIVE_*) is configured while PAYMENTS_LIVE=false. It moves '
                .'real money, and switching to live is a human decision (docs/elesitesi-lepesek.md). Refusing to boot.'
            );
        }

        // A sandbox slot that is filled must point at a sandbox host: the
        // only thing that keeps a mistyped base URL from charging for real.
        if ((string) Config::get('ventpay.payments.elavon.secret_key', '') !== '') {
            self::baseUrl(Mode::Test);
        }

        if ($production !== '') {
            self::baseUrl(Mode::Live);
        }
    }
}
