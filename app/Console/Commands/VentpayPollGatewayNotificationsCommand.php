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
    /** A payment or refund in none of these is still moving, at any age. */
    private const FINAL_STATES = ['succeeded', 'failed', 'canceled'];

    private const HORIZON_DEFAULT_DAYS = 180;

    private const HORIZON_FLOOR_DAYS = 120;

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
                // Not an alarm: on record, so "deliberately idle" is told apart
                // from "the scheduler stopped".
                $this->components->info("{$provider} ({$mode->value}): skipped — no account needs the feed.");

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
     * A tenant whose account of this provider in this world still needs the
     * feed: the credential is the deployment's, so any such tenant reads the
     * same feed for all of them.
     *
     * Needs it = the account is ACTIVE (new charges go there), or it still
     * holds something the feed can move (owner decision, 2026-12-11: the
     * `vemoa` tenant went back to Stripe, the Elavon adapter stays):
     *  - an undetached card of the provider: renewals are charged on the
     *    gateway that saved it;
     *  - an open card page of the provider: a card saved there is reported
     *    only through the feed;
     *  - a payment through one of its cards, or a refund of such a payment,
     *    that has not reached a final state, whatever its age: only a
     *    notification settles it;
     *  - a payment through one younger than the object horizon: a late
     *    settlement or refund notification can still reach it. The adapter
     *    reads no disputes, so the horizon is a margin, not a dispute window.
     * A registered account with none of these is not read at all: no call,
     * no alarm. Every query also names the tenant and the world, beside RLS.
     */
    private function tenantWithAccount(TenantDirectory $directory, TenantContext $tenants, string $provider, Mode $mode): ?string
    {
        $horizon = Carbon::now()->subDays($this->horizonDays());
        $live = $mode->isLive();

        foreach ($directory->all() as $tenant) {
            $tenantId = $tenant->id;
            $needs = $tenants->runFor($tenantId, function () use ($provider, $live, $horizon, $tenantId): bool {
                $scoped = fn (string $table) => DB::table($table)->where("{$table}.tenant_id", $tenantId)->where("{$table}.livemode", $live);

                // The full alias, not the table name, scopes the joined queries.
                $viaCard = fn (string $alias) => fn ($join) => $join
                    ->on('m.tenant_id', '=', "{$alias}.tenant_id")
                    ->on('m.id', '=', "{$alias}.payment_method_id");

                $accounts = $scoped('gateway_accounts')->where('provider', $provider);

                if (! $accounts->exists()) {
                    return false;
                }

                $payments = fn () => DB::table('payments as p')
                    ->join('payment_methods as m', $viaCard('p'))
                    ->where('p.tenant_id', $tenantId)->where('p.livemode', $live)
                    ->where('m.provider', $provider);

                return (clone $accounts)->where('active', true)->exists()
                    || $scoped('payment_methods')->where('provider', $provider)->whereNull('detached_at')->exists()
                    || $scoped('checkout_sessions')->where('provider', $provider)->where('status', 'open')
                        ->where(fn ($q) => $q->where('expires_at', '>', Carbon::now())
                            ->orWhere(fn ($q) => $q->whereNull('expires_at')->where('created_at', '>', Carbon::now()->subDay())))
                        ->exists()
                    || $payments()->where(fn ($q) => $q->whereNotIn('p.state', self::FINAL_STATES)->orWhere('p.created_at', '>', $horizon))->exists()
                    || $payments()->join('refunds as r', fn ($join) => $join->on('r.tenant_id', '=', 'p.tenant_id')->on('r.payment_id', '=', 'p.id'))
                        ->where('r.livemode', $live)->whereNotIn('r.state', self::FINAL_STATES)->exists();
            }, $mode);

            if ($needs) {
                return $tenantId;
            }
        }

        return null;
    }

    /**
     * The object horizon. A typo must not quietly shrink it to a blind spot:
     * an unreadable value falls back to the default, a too short one to the
     * floor, and both are logged.
     */
    private function horizonDays(): int
    {
        $configured = Config::get('ventpay.payments.elavon.poll_object_horizon_days', self::HORIZON_DEFAULT_DAYS);

        if (! is_int($configured) && ! (is_string($configured) && ctype_digit($configured))) {
            Log::warning('ventpay.payments.elavon.poll_object_horizon_days is not a whole number; the default applies.', ['default' => self::HORIZON_DEFAULT_DAYS]);

            return self::HORIZON_DEFAULT_DAYS;
        }

        if ((int) $configured < self::HORIZON_FLOOR_DAYS) {
            Log::warning('ventpay.payments.elavon.poll_object_horizon_days is below the floor; the floor applies.', ['floor' => self::HORIZON_FLOOR_DAYS]);

            return self::HORIZON_FLOOR_DAYS;
        }

        return (int) $configured;
    }
}
