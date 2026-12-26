<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Changelog;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * ventPay's public release notes in the family's changelog-feed shape
 * (`{ entries: [{id, version, title, body, kind, published_at, url}] }`).
 *
 * The entries are written by a person; this is what makes sure none of them
 * can carry more than the contract allows. A malformed entry is left out (the
 * rest still go), text is plain — markup is stripped — and a link that is not
 * https on ventPay's own domain or one of its subdomains is dropped, the
 * entry kept without it. Pure: no I/O, no clock.
 */
final class ChangelogFeed
{
    public const KINDS = ['feature', 'improvement', 'fix'];

    private const ID = '/^[A-Za-z0-9._:-]{1,64}\z/';

    private const MAX_TITLE = 200;

    private const MAX_BODY = 5000;

    /**
     * @param  mixed  $decoded  the file's JSON, decoded
     * @param  string  $ownHost  ventPay's own host (`pay.ventureco.app`)
     * @return list<array<string, string>> newest first
     */
    public static function entries(mixed $decoded, string $ownHost): array
    {
        if (! is_array($decoded) || ! is_array($decoded['entries'] ?? null)) {
            return [];
        }

        $entries = [];

        foreach ($decoded['entries'] as $raw) {
            $entry = is_array($raw) ? self::entry($raw, strtolower($ownHost)) : null;

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        usort($entries, fn (array $a, array $b): int => [$b['published_at'], $b['id']] <=> [$a['published_at'], $a['id']]);

        return $entries;
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, string>|null
     */
    private static function entry(array $raw, string $ownHost): ?array
    {
        foreach (['id', 'version', 'title', 'body', 'kind', 'published_at'] as $field) {
            if (! is_string($raw[$field] ?? null)) {
                return null;
            }
        }

        $title = self::plain($raw['title'], self::MAX_TITLE);
        $body = self::plain($raw['body'], self::MAX_BODY);
        $version = self::plain($raw['version'], 32);
        $published = self::utc($raw['published_at']);

        if (preg_match(self::ID, $raw['id']) !== 1 || ! in_array($raw['kind'], self::KINDS, true)
            || $title === '' || $version === '' || $published === null) {
            return null;
        }

        $entry = [
            'id' => $raw['id'],
            'version' => $version,
            'title' => $title,
            'body' => $body,
            'kind' => $raw['kind'],
            'published_at' => $published,
        ];

        if (is_string($raw['url'] ?? null) && self::isOwnLink($raw['url'], $ownHost)) {
            $entry['url'] = $raw['url'];
        }

        return $entry;
    }

    private static function plain(string $text, int $max): string
    {
        $plain = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return mb_substr($plain, 0, $max);
    }

    private static function utc(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/', $value) !== 1) {
            return null;
        }

        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return null;
        }
    }

    /** https, no userinfo, no port, on the own host or a subdomain of it. */
    private static function isOwnLink(string $url, string $ownHost): bool
    {
        if ($ownHost === '' || strlen($url) > 2048 || preg_match('#^https://([a-z0-9.-]+)(?:/[^\s@\\\\]*)?\z#i', $url, $m) !== 1) {
            return false;
        }

        $host = strtolower($m[1]);

        return $host === $ownHost || str_ends_with($host, '.'.$ownHost);
    }
}
