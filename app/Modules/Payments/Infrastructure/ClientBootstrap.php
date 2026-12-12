<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Gateway\AccountSessionResult;

/**
 * The one opaque field `/v1` hands to the browser (ADR 0012 5., owner
 * decision 2026-12-11, #149 A): a versioned base64url blob. Its header says
 * which of the provider's components the SDK loads; its body carries the
 * session secret and the public key. Only `@venture-co-group/sdk` opens it —
 * so `/v1` names no provider and has no `client_secret` field, and the
 * consuming app's code never says which provider is behind it.
 *
 * Not encryption: the browser must read it, and it does. What it keeps out is
 * the provider's vocabulary from the contract, not the secret from its owner.
 */
final class ClientBootstrap
{
    public const VERSION = 1;

    /**
     * `l` (V5a, additive within v1): the language the component speaks, a
     * two-letter code; absent when the caller named none — the component then
     * follows the browser.
     */
    public static function encode(AccountSessionResult $session, ?string $locale = null): string
    {
        $json = json_encode([
            'v' => self::VERSION,
            'c' => $session->component,
            's' => $session->secret,
            'k' => $session->publicKey,
            'e' => $session->expiresAt->getTimestamp(),
        ] + ($locale === null ? [] : ['l' => $locale]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * The SDK's side, here for the tests and for nothing else.
     *
     * @return array{v: int, c: string, s: string, k: ?string, e: int, l?: string}
     */
    public static function decode(string $blob): array
    {
        /** @var array{v: int, c: string, s: string, k: ?string, e: int, l?: string} */
        return json_decode((string) base64_decode(strtr($blob, '-_', '+/'), true), true, 4, JSON_THROW_ON_ERROR);
    }
}
