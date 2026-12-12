<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

/**
 * One entry of a tenant's return allow-list (`tenant_return_urls`, Connect
 * V5a, ADR 0012 4. and 7.): an origin — scheme, host, port — and nothing
 * more. A hosted page sends the browser back only to an address whose origin
 * is on the list.
 *
 * Two kinds: an https origin (a web app), and a native app's own scheme for
 * the onboarding deep link (`com.vemoa.business://onboarding`, reverse-DNS). Plain http is
 * never one, and neither is a scheme a browser would execute or hand to
 * another app (`javascript:`, `data:`, `intent:` …).
 *
 * An address is taken apart once, here, and refused when it could be read two
 * ways (user info, a backslash, whitespace): what is compared is what the
 * browser will open.
 */
final readonly class ReturnOrigin
{
    private const SCHEMES_NEVER = [
        'http', 'javascript', 'vbscript', 'data', 'file', 'blob', 'about', 'ftp', 'ws', 'wss',
        'intent', 'content', 'chrome', 'view-source', 'mailto', 'tel', 'sms', 'jar', 'ldap', 'ssh',
    ];

    private const TRAMPOLINES = '/^(x-safari-|googlechrome|firefox|microsoft-edge|opera|itms|itmss|itms-)/';

    private const ENTRY = '~^([a-z][a-z0-9+.-]{1,62})://([a-z0-9.-]{1,253})(?::([0-9]{1,5}))?/?$~i';

    private const LABEL = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    private function __construct(
        public string $scheme,
        public string $host,
        public ?int $port,
    ) {}

    /** An allow-list entry as an operator writes it; null when it is not one. */
    public static function parse(string $entry): ?self
    {
        if (strlen($entry) > 300 || preg_match(self::ENTRY, $entry, $m) !== 1) {
            return null;
        }

        return self::of($m[1], $m[2], ($m[3] ?? '') === '' ? null : (int) $m[3]);
    }

    /** The origin of a full address; null when it has none, or could be read two ways. */
    public static function ofUrl(string $url): ?self
    {
        // Whitespace, control characters and backslashes are where a parser
        // and a browser disagree about the host.
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return self::of($parts['scheme'], $parts['host'], $parts['port'] ?? null);
    }

    public function value(): string
    {
        return $this->scheme.'://'.$this->host.($this->port === null ? '' : ':'.$this->port);
    }

    /** An https origin, as opposed to a native app's scheme. */
    public function isWeb(): bool
    {
        return $this->scheme === 'https';
    }

    public function equals(self $other): bool
    {
        return $this->value() === $other->value();
    }

    private static function of(string $scheme, string $host, ?int $port): ?self
    {
        $scheme = strtolower($scheme);
        $host = strtolower($host);

        if (preg_match('/^[a-z][a-z0-9+.-]{1,62}$/', $scheme) !== 1 || in_array($scheme, self::SCHEMES_NEVER, true)) {
            return null;
        }

        // An app's own scheme is reverse-DNS (`com.vemoa.business`): a bare
        // word can be claimed by any app on the device. And never a browser's
        // or a store's trampoline, which opens another app with what follows.
        if ($scheme !== 'https' && (! str_contains($scheme, '.') || preg_match(self::TRAMPOLINES, $scheme) === 1)) {
            return null;
        }

        if (strlen($host) > 253) {
            return null;
        }

        foreach (explode('.', $host) as $label) {
            if (preg_match(self::LABEL, $label) !== 1) {
                return null;
            }
        }

        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        return new self($scheme, $host, $scheme === 'https' && $port === 443 ? null : $port);
    }
}
