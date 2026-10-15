<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use InvalidArgumentException;

/**
 * The address guard, with real DNS behind it.
 *
 * The host is resolved and every address it resolves to is checked. The
 * name is not enough: a name that resolves to 127.0.0.1 passes any check made
 * of strings, and a name that resolves differently on the second lookup —
 * rebinding — passes a check made once. Registration refuses what it can see;
 * delivery checks again, because DNS is somebody else's mutable state.
 */
final readonly class DnsOutboundAddresses implements OutboundAddresses
{
    /**
     * @param  (callable(string): (list<array<string, mixed>>|false))|null  $resolver
     *                                                                                 the lookup, injectable so the
     *                                                                                 branch can be tested without a
     *                                                                                 network
     */
    public function __construct(private mixed $resolver = null) {}

    /**
     * Ranges nothing outside this building has any business reaching.
     *
     * @var list<string>
     */
    private const FORBIDDEN = [
        '0.0.0.0/8',        // "this network"
        '10.0.0.0/8',       // private
        // The one range PHP's own filter does NOT refuse. Everything else on
        // this list is belt and braces; this line is the belt.
        '100.64.0.0/10',    // carrier NAT
        '127.0.0.0/8',      // loopback — us
        '169.254.0.0/16',   // link local — cloud metadata lives here
        '172.16.0.0/12',    // private
        '192.0.0.0/24',     // IETF protocol assignments
        '192.168.0.0/16',   // private
        '198.18.0.0/15',    // benchmarking
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved
    ];

    /**
     * IPv6 forms that carry an IPv4 address inside them.
     *
     * PHP's filter refuses the native private and reserved v6 ranges, and
     * stops there — so a translation prefix wrapping a private v4 address
     * walks straight through. Measured: `64:ff9b::7f00:1` is 127.0.0.1 behind
     * NAT64, and it passed everything.
     *
     * @var list<string>
     */
    private const FORBIDDEN_V6_PREFIXES = [
        '64:ff9b:',     // NAT64 well-known
        '64:ff9b:1:',   // NAT64 local-use
        '2002:',        // 6to4 — the embedded v4 address decides, so refuse all
        '::ffff:',      // v4-mapped
        '::',           // unspecified, and loopback ::1 begins here too
    ];

    public function assertDeliverable(string $url): void
    {
        $this->pinFor($url);
    }

    public function pinFor(string $url): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host']) || ($parts['scheme'] ?? '') !== 'https') {
            throw new InvalidArgumentException('A webhook endpoint must be an https URL with a host.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            // Credentials in a URL end up in the audit trail, in logs, and in
            // support screenshots — and the trail is append-only, so "for
            // ever" is literal. A consumer that needs authentication gets a
            // header, not a password in a column.
            throw new InvalidArgumentException('A webhook endpoint URL must not carry credentials.');
        }

        $host = trim($parts['host'], '[]');

        if (preg_match('/[^\x21-\x7e]/', $host) === 1) {
            // A name cURL would rewrite (IDN → punycode) is a name the pin
            // below would not match — cURL would then resolve it itself, and
            // the rebinding window is open again (#102 review). Registration
            // refuses these already; this does not lean on that.
            throw new InvalidArgumentException('A webhook endpoint host must be plain ASCII (use the punycode form).');
        }

        if (str_ends_with(strtolower($host), '.internal') || strtolower($host) === 'localhost') {
            throw new InvalidArgumentException('A webhook endpoint must be reachable from outside.');
        }

        if (ctype_digit($host)) {
            // `https://2130706433/` is 127.0.0.1 to cURL and nonsense to a
            // resolver, so today it fails by accident — the lookup finds
            // nothing. Refused on purpose instead, because an accident is not
            // a guarantee.
            throw new InvalidArgumentException('A webhook endpoint host must be a name or a literal address.');
        }

        $addresses = $this->addressesOf($host);

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                // Named, not hinted: the tenant typed this and has to be able
                // to fix it. The address is theirs, not ours, so saying it
                // leaks nothing.
                throw new InvalidArgumentException("A webhook endpoint may not point at {$address}.");
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            // A literal address is what the client connects to anyway.
            return null;
        }

        // Every address passed; the connection goes to them and to nothing a
        // later lookup might say (#102) — all of them, so cURL still falls
        // back between v6 and v4 the way it would have.
        //
        // Not effective through a forward proxy (the proxy resolves): this
        // deployment uses none, and adding one means pinning there instead.
        $port = (int) ($parts['port'] ?? 443);
        $pinned = array_map(fn (string $address): string => str_contains($address, ':') ? '['.$address.']' : $address, array_values(array_unique($addresses)));

        return $host.':'.$port.':'.implode(',', $pinned);
    }

    /**
     * Every address a host resolves to.
     *
     * Every one, not the first: a name with one public and one loopback record
     * is the standard way round a check that stops at the first answer.
     *
     * @return list<string>
     */
    private function addressesOf(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $resolve = $this->resolver ?? static fn (string $name): array|false => @dns_get_record($name, DNS_A | DNS_AAAA);

        /** @var list<array<string, mixed>>|false $records */
        $records = $resolve($host);

        if ($records === false || $records === []) {
            throw new InvalidArgumentException("The host {$host} does not resolve.");
        }

        $addresses = [];

        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        if ($addresses === []) {
            throw new InvalidArgumentException("The host {$host} does not resolve to an address.");
        }

        return $addresses;
    }

    private function isPublic(string $address): bool
    {
        // PHP's own filter knows the reserved and private ranges for both
        // families, and knowing them is a job for a maintained library rather
        // than for a list somebody updates when a new RFC lands.
        if (filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false) {
            return false;
        }

        $lower = strtolower($address);

        foreach (self::FORBIDDEN_V6_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return false;
            }
        }

        // And the range that filter does not treat as reserved: carrier NAT.
        foreach (self::FORBIDDEN as $range) {
            if ($this->inRange($address, $range)) {
                return false;
            }
        }

        return true;
    }

    private function inRange(string $address, string $range): bool
    {
        [$subnet, $bits] = explode('/', $range);

        $ip = ip2long($address);
        $net = ip2long($subnet);

        if ($ip === false || $net === false) {
            // An IPv6 address against an IPv4 range: not this range's business.
            // The filter above has already refused the IPv6 private ranges.
            return false;
        }

        $mask = -1 << (32 - (int) $bits);

        return ($ip & $mask) === ($net & $mask);
    }
}
