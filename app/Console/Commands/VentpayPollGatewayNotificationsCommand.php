<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Payments\Domain\Contracts\NotificationFeeds;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use App\Support\Logging\SafeReason;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Pulls a gateway's notifications into the same pipeline a pushed webhook
 * feeds (owner decision, 2026-11-01: Elavon's pull feed is the primary
 * channel — a push endpoint disables itself after four failed deliveries).
 *
 * Per world whose credential has an account on record: the feed is read from
 * the last successful run (minus an overlap), each notification stored raw
 * and deduplicated by its id — the same unique index a repeated push stops at —
 * and queued for processing, which asks the provider for the resource. A
 * notification is never applied from its body.
 *
 * The cursor lives in the cache: losing it costs one longer look back
 * (`poll_lookback_hours`), never an event, because the store deduplicates.
 */
final class VentpayPollGatewayNotificationsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:poll-gateway-notifications {provider=elavon : The gateway whose feed is read}';

    /** @var string */
    protected $description = 'Read a gateway\'s notification feed into the inbound event pipeline';

    public function handle(TenantDirectory $directory, TenantContext $tenants, NotificationFeeds $feeds, GatewayEvents $events): int
    {
        $provider = (string) $this->argument('provider');
        $live = Config::get('ventpay.live.payments') === true;
        $failed = false;

        // The live world only while real money may move; its events are not
        // held here, they are read only when they can be processed.
        foreach (Mode::served($live) as $mode) {
            $tenant = $this->tenantWithAccount($directory, $tenants, $provider, $mode);

            if ($tenant === null) {
                continue;
            }

            $cursorKey = "ventpay:gateway-poll:{$provider}:{$mode->value}";
            $startedAt = Carbon::now();
            $since = $this->since(Cache::get($cursorKey));

            try {
                [$read, $cursor] = $tenants->runFor($tenant, function () use ($feeds, $provider, $since, $events, $mode, $startedAt): array {
                    $gateway = $feeds->for($provider);

                    if ($gateway === null) {
                        throw new RuntimeException("The {$provider} gateway has no notification feed.");
                    }

                    $stored = 0;
                    $batch = $gateway->notificationsSince($since);

                    foreach ($batch->notifications as $notification) {
                        $event = $events->record($provider, $notification->event, $notification->payload, $mode->isLive());

                        if ($event !== null) {
                            ProcessGatewayEvent::dispatch($event->id);
                            $stored++;
                        }
                    }

                    // The whole window read: the next run starts from this
                    // run's start. A partial one (a list cut at its page
                    // limit, or unreadable) does not move the cursor at all:
                    // the next run reads the same window again, and the store
                    // drops what it already has. Never past the unread.
                    $cursor = $batch->complete ? $startedAt->toIso8601String() : null;

                    if (! $batch->complete) {
                        Log::error('A gateway notification feed was read only in part; the window is read again next run.', [
                            'provider' => $provider,
                            'mode' => $mode->value,
                        ]);
                    }

                    return [$stored, $cursor];
                }, $mode);
            } catch (RuntimeException $e) {
                // The cursor stays where it was: the next run reads the same
                // window again, and the store drops what it already has.
                Log::error('A gateway notification feed could not be read.', [
                    'provider' => $provider,
                    'mode' => $mode->value,
                    'reason' => SafeReason::of($e),
                ]);
                $failed = true;

                continue;
            }

            if (is_string($cursor)) {
                Cache::forever($cursorKey, Carbon::parse($cursor)->toIso8601String());
            }

            $this->components->info("{$provider} ({$mode->value}): {$read} new notification(s).");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function since(mixed $cursor): Carbon
    {
        $overlap = (int) Config::get('ventpay.payments.elavon.poll_overlap_minutes', 15);
        $lookback = Carbon::now()->subHours((int) Config::get('ventpay.payments.elavon.poll_lookback_hours', 48));

        if (! is_string($cursor) || ! Carbon::canBeCreatedFromFormat($cursor, Carbon::ATOM)) {
            return $lookback;
        }

        $from = Carbon::createFromFormat(Carbon::ATOM, $cursor);

        // Never further back than the look-back, never later than "now".
        return $from === null || $from->lt($lookback) ? $lookback : $from->subMinutes($overlap);
    }

    /**
     * A tenant with an account of this provider in this world: the account
     * gate every call passes needs one, and the credential is the
     * deployment's, so any such tenant reads the same feed.
     */
    private function tenantWithAccount(TenantDirectory $directory, TenantContext $tenants, string $provider, Mode $mode): ?string
    {
        foreach ($directory->all() as $tenant) {
            $has = $tenants->runFor($tenant->id, fn (): bool => DB::table('gateway_accounts')
                ->where('provider', $provider)->where('livemode', $mode->isLive())->exists(), $mode);

            if ($has) {
                return $tenant->id;
            }
        }

        return null;
    }
}
