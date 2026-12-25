<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application\Realtime;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Domain\Realtime\AdminChannel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;

/**
 * Whether the shell may open a socket, and where (M7.2).
 *
 * ON means the broadcast connection is `reverb` AND it has a key and a secret.
 * Anything less — the default `null` driver, a half-filled environment — is
 * OFF, and the bell polls as it always did. This reads configuration and
 * switches nothing.
 *
 * What it tells a browser is public by design in the Pusher protocol: the app
 * KEY, the address, and the one channel of THIS session's tenant and world.
 * The secret never leaves the server — it only signs the channel
 * authorisation.
 */
final readonly class RealtimeSettings
{
    public const AUTH_ENDPOINT = '/admin/broadcasting/auth';

    public function __construct(private AdminScope $scope) {}

    public function enabled(): bool
    {
        return Config::get('broadcasting.default') === 'reverb'
            && $this->filled(Config::get('broadcasting.connections.reverb.key'))
            && $this->filled(Config::get('broadcasting.connections.reverb.secret'));
    }

    /**
     * The channel this session may subscribe to, or null: no tenant in view
     * has no channel.
     */
    public function channelOfSession(): ?AdminChannel
    {
        $tenantId = $this->scope->sessionTenant();

        return $tenantId === null ? null : new AdminChannel($tenantId, $this->scope->sessionMode());
    }

    /**
     * @return array{key: string, url: string, channel: string, authEndpoint: string}|null
     */
    public function forShell(Request $request): ?array
    {
        $channel = $this->enabled() ? $this->channelOfSession() : null;

        if ($channel === null) {
            return null;
        }

        $configured = Config::get('ventpay.realtime.public_url');

        return [
            'key' => (string) Config::get('broadcasting.connections.reverb.key'),
            // Same origin by default: the in-image web tier proxies `/app` to Reverb.
            'url' => $this->filled($configured)
                ? rtrim((string) $configured, '/')
                : ($request->isSecure() ? 'wss://' : 'ws://').$request->getHttpHost().'/app',
            'channel' => $channel->privateName(),
            'authEndpoint' => self::AUTH_ENDPOINT,
        ];
    }

    private function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
