<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain\Realtime;

use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Str;

/**
 * The realtime channel of ONE tenant in ONE world (M7.2).
 *
 * The name is the whole isolation boundary: a test-world alarm is announced
 * on the `test` channel and a live-world one on the `live` channel, so a browser looking at one
 * world is never told about the other, and a tenant's channel carries only
 * that tenant's alarms.
 *
 * Parsing is as strict as writing: exactly `ventpay.admin.<uuid>.<test|live>`,
 * optionally behind the `private-` prefix a Pusher client adds. Anything else
 * — a wildcard, an upper-case world, a trailing newline — is not a channel of
 * ours, and nobody is signed up to it.
 */
final readonly class AdminChannel
{
    private const PREFIX = 'ventpay.admin.';

    public function __construct(
        public string $tenantId,
        public Mode $mode,
    ) {}

    public function name(): string
    {
        return self::PREFIX.$this->tenantId.'.'.$this->mode->value;
    }

    /** What the client subscribes to, and what the broadcaster signs. */
    public function privateName(): string
    {
        return 'private-'.$this->name();
    }

    public static function parse(string $channel): ?self
    {
        $name = str_starts_with($channel, 'private-') ? substr($channel, strlen('private-')) : $channel;

        // `D`: without it `$` also matches before a trailing newline.
        if (preg_match('/\Aventpay\.admin\.([0-9a-f-]{36})\.(test|live)\z/D', $name, $parts) !== 1 || ! Str::isUuid($parts[1])) {
            return null;
        }

        return new self($parts[1], Mode::from($parts[2]));
    }
}
