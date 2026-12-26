<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application\Realtime;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Domain\Realtime\AdminChannel;
use Illuminate\Support\Facades\Config;

/**
 * Whether the shell may open a socket, and where (M7.2).
 *
 * ON means the broadcast connection is `reverb` AND it has a key and a secret of
 * at least 32 characters.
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

    /** As deploy/set-secret.sh demands (`openssl rand -hex 32`): a short secret signs weakly. */
    public const MIN_SECRET_LENGTH = 32;

    public function __construct(private AdminScope $scope) {}

    public function enabled(): bool
    {
        return Config::get('broadcasting.default') === 'reverb'
            && $this->filled(Config::get('broadcasting.connections.reverb.key'))
            && $this->strongSecret(Config::get('broadcasting.connections.reverb.secret'));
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
    public function forShell(): ?array
    {
        $channel = $this->enabled() ? $this->channelOfSession() : null;

        if ($channel === null) {
            return null;
        }

        $url = $this->socketUrl();

        if ($url === null) {
            return null;
        }

        return [
            'key' => (string) Config::get('broadcasting.connections.reverb.key'),
            'url' => $url,
            'channel' => $channel->privateName(),
            'authEndpoint' => self::AUTH_ENDPOINT,
        ];
    }

    /**
     * `VENTPAY_REALTIME_PUBLIC_URL` when the browser must connect elsewhere; else the
     * application's own origin (APP_URL) under `/app`, which the in-image web tier proxies
     * to Reverb. FROM CONFIGURATION, never the request's Host header: that is the
     * client's to write. Neither set: no address, no socket, the bell polls.
     */
    private function socketUrl(): ?string
    {
        $configured = Config::get('ventpay.realtime.public_url');

        if ($this->filled($configured)) {
            return rtrim((string) $configured, '/');
        }

        $origin = parse_url((string) Config::get('app.url'));
        $host = is_array($origin) ? ($origin['host'] ?? null) : null;

        if (! is_string($host) || $host === '') {
            return null;
        }

        return (($origin['scheme'] ?? 'https') === 'https' ? 'wss://' : 'ws://').$host.(isset($origin['port']) ? ':'.$origin['port'] : '').'/app';
    }

    private function strongSecret(mixed $value): bool
    {
        return is_string($value) && strlen(trim($value)) >= self::MIN_SECRET_LENGTH;
    }

    private function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
