<?php

declare(strict_types=1);

namespace App\Modules\Platform\Providers;

use App\Modules\Admin\Domain\AdminSessionKey;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\AuditTrail;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\FileStore;
use App\Modules\Platform\Domain\Contracts\IdempotencyStore;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\MailTransport;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use App\Modules\Platform\Domain\Contracts\NotificationCatalogue;
use App\Modules\Platform\Domain\Contracts\NotificationSettings;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\OutboxDeadLetters;
use App\Modules\Platform\Domain\Contracts\OutboxLookup;
use App\Modules\Platform\Domain\Contracts\OutboxMoments;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\RoleLimits;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Contracts\TenantSettings;
use App\Modules\Platform\Domain\Contracts\TenantTermsStore;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Platform\Domain\Money\Rounding;
use App\Modules\Platform\Domain\Outbox\OutboxAlarmRaised;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Infrastructure\Alerts\MailOperatorAlerts;
use App\Modules\Platform\Infrastructure\Audit\DatabaseAuditLog;
use App\Modules\Platform\Infrastructure\Audit\DatabaseAuditTrail;
use App\Modules\Platform\Infrastructure\Audit\RequestActor;
use App\Modules\Platform\Infrastructure\Audit\RoleAuthorization;
use App\Modules\Platform\Infrastructure\Authorization\DatabaseRoleLimits;
use App\Modules\Platform\Infrastructure\DatabaseMaintenanceLog;
use App\Modules\Platform\Infrastructure\Idempotency\DatabaseIdempotencyStore;
use App\Modules\Platform\Infrastructure\Mail\MailerFactory;
use App\Modules\Platform\Infrastructure\Mail\VentMailClient;
use App\Modules\Platform\Infrastructure\Money\DatabaseCurrencies;
use App\Modules\Platform\Infrastructure\Notifications\DatabaseNotificationSettings;
use App\Modules\Platform\Infrastructure\Notifications\TaggedNotificationCatalogue;
use App\Modules\Platform\Infrastructure\Outbox\DatabaseOutbox;
use App\Modules\Platform\Infrastructure\Outbox\DatabaseOutboxDeadLetters;
use App\Modules\Platform\Infrastructure\Outbox\DatabaseOutboxLookup;
use App\Modules\Platform\Infrastructure\Outbox\DatabaseOutboxMoments;
use App\Modules\Platform\Infrastructure\PublicLink\DatabasePublicLinkRoutes;
use App\Modules\Platform\Infrastructure\Reasons\DatabaseReasons;
use App\Modules\Platform\Infrastructure\Secrets\SecretSealerFactory;
use App\Modules\Platform\Infrastructure\Storage\FileStoreFactory;
use App\Modules\Platform\Infrastructure\Tenancy\DatabaseTenantReturnOrigins;
use App\Modules\Platform\Infrastructure\Tenancy\DatabaseTenants;
use App\Modules\Platform\Infrastructure\Tenancy\DatabaseTenantSettings;
use App\Modules\Platform\Infrastructure\Tenancy\DatabaseTenantTermsStore;
use App\Modules\Platform\Infrastructure\Tenancy\PostgresTenantContext;
use App\Modules\Platform\Infrastructure\Tracing\ContextTrace;
use App\Providers\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * Platform module — Money value object, idempotency, audit, outbox, TenantContext and RLS plumbing.
 */
final class PlatformServiceProvider extends ModuleServiceProvider
{
    /** @see warnAboutNullDriversInProduction() — once per process, not per request. */
    private static bool $warnedAboutNullDrivers = false;

    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            TenantContext::class => PostgresTenantContext::class,
            Currencies::class => DatabaseCurrencies::class,
            IdempotencyStore::class => DatabaseIdempotencyStore::class,
            AuditLog::class => DatabaseAuditLog::class,
            AuditTrail::class => DatabaseAuditTrail::class,
            MaintenanceLog::class => DatabaseMaintenanceLog::class,
            Outbox::class => DatabaseOutbox::class,
            OutboxDeadLetters::class => DatabaseOutboxDeadLetters::class,
            OutboxLookup::class => DatabaseOutboxLookup::class,
            OutboxMoments::class => DatabaseOutboxMoments::class,
            Reasons::class => DatabaseReasons::class,
            Trace::class => ContextTrace::class,
            CurrentActor::class => RequestActor::class,
            Authorization::class => RoleAuthorization::class,
            RoleLimits::class => DatabaseRoleLimits::class,
            Tenants::class => DatabaseTenants::class,
            TenantDirectory::class => DatabaseTenants::class,
            TenantTermsStore::class => DatabaseTenantTermsStore::class,
            TenantSettings::class => DatabaseTenantSettings::class,
            TenantReturnOrigins::class => DatabaseTenantReturnOrigins::class,
            OperatorAlerts::class => MailOperatorAlerts::class,
            // Application depends on this, not on the Infrastructure client
            // directly (SendVentMailMessage) — Http → Application → Domain
            // ← Infrastructure, and a job importing an adapter class is that
            // boundary crossed from the inside.
            MailTransport::class => VentMailClient::class,
            NotificationCatalogue::class => TaggedNotificationCatalogue::class,
            NotificationSettings::class => DatabaseNotificationSettings::class,
        ];
    }

    public function register(): void
    {
        parent::register();

        // ventMail and ventVault own these capabilities, and both resolve
        // through a factory rather than a fixed binding: a switch nothing
        // reads is not a switch, and the day an adapter exists its live gate
        // has to already be in the path.
        $this->app->scoped(
            Mailer::class,
            fn ($app): Mailer => $app->make(MailerFactory::class)->make()
        );

        $this->app->scoped(
            FileStore::class,
            fn ($app): FileStore => $app->make(FileStoreFactory::class)->make()
        );

        // ADR 0014: the real sealer with the native library and a valid root key
        // ring, the Null sealer (with a reason) without — never a boot failure.
        $this->app->scoped(
            SecretSealer::class,
            fn ($app): SecretSealer => $app->make(SecretSealerFactory::class)->make()
        );

        // ADR 0014 9.: the columns that hold sealed secrets, registered by their
        // modules' providers; one registry, read by the rewrap and status commands.
        $this->app->singleton(SealedColumns::class);

        // ADR 0007: the one store a token page finds its tenant in.
        $this->app->scoped(PublicLinkRoutes::class, DatabasePublicLinkRoutes::class);
    }

    /**
     * A Null driver in production is not a configuration nuance: every
     * payment "succeeds" without money moving, every invoice gets a
     * placeholder number, and entitlements stay open. The switches guard the
     * live direction; nothing guards this one, so at least it says so.
     *
     * Once per process, not once per request. A critical line that arrives a
     * few thousand times a minute gets filtered within a fortnight, and then
     * the critical lines that matter are filtered with it.
     *
     * Not in the Reverb relay: that container is an internet-facing WebSocket
     * parser that deliberately gets no payments, invoicing or fx environment
     * (deploy/compose.prod.yml), so "null" there is true by design and says
     * nothing about the deployment. It handles no money and issues no document.
     */
    public function warnAboutNullDriversInProduction(): void
    {
        if (self::$warnedAboutNullDrivers || ! $this->app->environment('production') || $this->runsAsRealtimeRelay()) {
            return;
        }

        self::$warnedAboutNullDrivers = true;

        $null = array_keys(array_filter([
            'payments' => $this->app->make(GatewayProviders::class)->configured() === 'null',
            'invoicing' => Config::get('ventpay.invoicing.driver') === 'null',
            'fx' => Config::get('ventpay.fx.provider') === 'null',
        ]));

        if ($null !== []) {
            Log::critical('ventPay is running with null drivers in production: '.implode(', ', $null).
                '. No money moves and no fiscal document is issued.');
        }
    }

    /**
     * The `reverb` role of the production image runs exactly `artisan reverb:start`
     * (docker/prod/entrypoint.sh): the command is the second word of the console
     * argv, never anything a web request can write.
     */
    private function runsAsRealtimeRelay(): bool
    {
        $argv = $_SERVER['argv'] ?? [];

        return $this->app->runningInConsole() && is_array($argv) && ($argv[1] ?? null) === 'reverb:start';
    }

    public function boot(): void
    {
        parent::boot();

        $this->refuseDatabaseSessions();
        $this->releaseTenantBetweenJobs();
        $this->assertSupportedRounding();
        $this->warnAboutNullDriversInProduction();
        $this->defineApiRateLimit();
        $this->alarmOnFailedSchedules();
    }

    /**
     * A scheduled job that fails reaches a person (HUMAN-QUEUE #60 (b)).
     *
     * The scheduler runs in its own container and nothing read its exit
     * codes: a reconciliation that failed every night would have been
     * silent until a month would not close. Both shapes of failure — a job
     * that threw, and a command that returned non-zero (the scheduler turns
     * that into the same event) — go to the error log once, where the outbox
     * alarms already go and the alerting reads.
     */
    private function alarmOnFailedSchedules(): void
    {
        Event::listen(function (ScheduledTaskFailed $event): void {
            $task = (string) ($event->task->description ?? $event->task->command);

            Log::error('A scheduled job failed.', [
                'task' => $task,
                'exception' => $event->exception::class,
            ]);

            // And by e-mail (owner decision D3, 2026-10-26): the task and the
            // exception's CLASS — its message may carry anything.
            $this->app->make(OperatorAlerts::class)->raise(new OperatorAlert(
                OperatorAlert::SCHEDULED_TASK_FAILED,
                self::taskName($task),
                $event->exception::class,
            ));
        });

        // An outbox alarm, by e-mail too (D3; HUMAN-QUEUE #26). Dispatched
        // inside the state change's transaction with the tenant and the world
        // still bound; the alerts never throw back into it.
        Event::listen(function (OutboxAlarmRaised $alarm): void {
            try {
                $tenants = $this->app->make(TenantContext::class);

                $this->app->make(OperatorAlerts::class)->raise(new OperatorAlert(
                    OperatorAlert::OUTBOX_ALARM,
                    $alarm->name,
                    $alarm->outboxEventId,
                    $tenants->has() ? $tenants->id() : null,
                    $tenants->has() ? $tenants->mode()->value : null,
                ));
            } catch (Throwable $e) {
                // Never into the state change's transaction; the alarm's own log line stands.
                Log::warning('An operator alert could not be raised for an outbox alarm.', [
                    'event' => $alarm->name,
                    'exception' => $e::class,
                ]);
            }
        });
    }

    /**
     * The command's own name out of a scheduled task's command line
     * (`'/usr/local/bin/php' 'artisan' ventpay:reconcile --livemode`), so the
     * alert names the job and not the interpreter's path.
     */
    private static function taskName(string $task): string
    {
        if (preg_match('/\bventpay:[a-z0-9:-]+/', $task, $match) === 1) {
            return $match[0];
        }

        // Every scheduled task is a `ventpay:` command today; anything else is
        // not named in a mail (a command line can carry arguments).
        return 'unnamed scheduled task';
    }

    /**
     * The /v1 ceiling (specifikáció 18.2).
     *
     * Keyed by tenant where one is bound, and by client or address otherwise,
     * so one noisy integration cannot spend another tenant's allowance — a
     * single global bucket would let a broken retry loop lock everyone out.
     */
    private function defineApiRateLimit(): void
    {
        // Two buckets, because they protect different things. The tenant one
        // runs after authentication and keeps one integration from spending
        // another's allowance; the address one runs before it, and is the only
        // thing standing in front of a caller with no valid token at all —
        // which is where token guessing and cheap database load come from.
        RateLimiter::for('ventpay-api', function (Request $request): Limit {
            $tenants = $this->app->make(TenantContext::class);
            // The caller's own identifier comes from the actor the auth
            // middleware bound — not from Identity's ServiceIdentity, because
            // the kernel importing a module is the dependency this whole
            // arrangement exists to avoid.
            $actor = $this->app->make(CurrentActor::class)->actor();
            $client = $actor->id === null ? '' : ':'.$actor->id;

            $key = $tenants->has() ? 'tenant:'.$tenants->id().$client : self::addressKey($request);

            return Limit::perMinute((int) Config::get('ventpay.api.rate_limit_per_minute'))->by($key);
        });

        // A fourth bucket, for reporting. Those endpoints read whole tables to
        // answer one question, and they run on the same database as the
        // payment path — which specifikáció 22 says must never share
        // resources with them. At the shared ceiling one tenant could hold
        // three hundred full scans a minute open; this is the number that
        // keeps a dashboard usable and an export from becoming an outage.
        RateLimiter::for('ventpay-reporting', function (Request $request): Limit {
            $tenants = $this->app->make(TenantContext::class);
            $actor = $this->app->make(CurrentActor::class)->actor();
            $client = $actor->id === null ? '' : ':'.$actor->id;

            $key = $tenants->has() ? 'reporting:'.$tenants->id().$client : self::addressKey($request);

            return Limit::perMinute((int) Config::get('ventpay.api.reporting_rate_limit_per_minute'))->by($key);
        });

        // A fifth, for the admin screens. They run the SAME whole-table
        // reporting reads the bucket above exists for — a browser page is not
        // a gentler caller than an API client — and they were unthrottled
        // until the second reviewer put the two side by side.
        //
        // Keyed by the signed-in subject rather than the tenant: an
        // administrator moves between tenants in one session, and a
        // per-tenant key would hand them a fresh allowance with every switch.
        // Falls back to the address, which is what an unauthenticated request
        // has — and those are refused a moment later anyway.
        RateLimiter::for('ventpay-admin', function (Request $request): Limit {
            // THE CONSTANT, not the string. Changing the key on the
            // middleware while a literal sits here would drop every
            // administrator silently onto the address bucket, and nothing
            // would say a word.
            $identity = $request->hasSession()
                ? $request->session()->get(AdminSessionKey::IDENTITY)
                : null;

            $key = $identity instanceof SsoIdentity
                ? 'admin:'.$identity->subject
                : self::addressKey($request);

            return Limit::perMinute((int) Config::get('ventpay.api.admin_rate_limit_per_minute'))->by($key);
        });

        // The platform view's own, tighter bucket, on top of the one above:
        // it runs a report per tenant (see the config).
        RateLimiter::for('ventpay-admin-platform', function (Request $request): Limit {
            $identity = $request->hasSession()
                ? $request->session()->get(AdminSessionKey::IDENTITY)
                : null;

            $key = $identity instanceof SsoIdentity
                ? 'admin-platform:'.$identity->subject
                : self::addressKey($request);

            return Limit::perMinute((int) Config::get('ventpay.api.admin_platform_rate_limit_per_minute'))->by($key);
        });

        // The connectors' connection test: each call reaches a provider, so
        // its own small bucket per administrator (UI v2 U8).
        RateLimiter::for('ventpay-admin-connection-test', function (Request $request): Limit {
            $identity = $request->hasSession()
                ? $request->session()->get(AdminSessionKey::IDENTITY)
                : null;

            $key = $identity instanceof SsoIdentity
                ? 'admin-connection-test:'.$identity->subject
                : self::addressKey($request);

            return Limit::perMinute((int) Config::get('ventpay.api.admin_connection_test_rate_limit_per_minute'))->by($key);
        });

        // The command palette's search, tighter than the page bucket above and
        // keyed the same way (the subject, not the tenant).
        RateLimiter::for('ventpay-admin-search', function (Request $request): Limit {
            $identity = $request->hasSession()
                ? $request->session()->get(AdminSessionKey::IDENTITY)
                : null;

            $key = $identity instanceof SsoIdentity
                ? 'admin-search:'.$identity->subject
                : self::addressKey($request);

            return Limit::perMinute((int) Config::get('ventpay.api.admin_search_rate_limit_per_minute'))->by($key);
        });

        RateLimiter::for('ventpay-unauthenticated', fn (Request $request): Limit => Limit::perMinute(
            (int) Config::get('ventpay.api.unauthenticated_rate_limit_per_minute')
        )->by(self::addressKey($request)));

        // A third bucket, because a provider's webhook endpoint is neither of
        // the above. It is unauthenticated, so it needs a ceiling; but it is
        // also how money reaches us, and a 429 makes Stripe retry and
        // eventually disable the endpoint. Generous enough that only an attack
        // reaches it, and keyed by address so one source cannot spend the
        // allowance of the real provider.
        RateLimiter::for('ventpay-webhook', fn (Request $request): Limit => Limit::perMinute(
            (int) Config::get('ventpay.api.webhook_rate_limit_per_minute')
        )->by(self::addressKey($request)));
    }

    /**
     * A caller's bucket, without keeping the address that names it.
     *
     * A rate limiter needs to tell one caller from another; it does not need
     * to know which caller. The twelfth prohibition says raw addresses are not
     * stored, and a Redis key is storage — it outlives the request, it is in
     * the backup, and it is readable by anything with the cache credentials.
     * A digest separates callers exactly as well.
     *
     * Not reversible in practice either: an address space small enough to
     * enumerate is the theoretical objection, and the answer to it is that
     * these keys expire in a minute.
     */
    private static function addressKey(Request $request): string
    {
        return 'ip:'.hash('sha256', (string) $request->ip());
    }

    /**
     * The rounding direction is configuration (specifikáció 6.3), and exactly
     * one value is implemented — half away from zero, see
     * docs/adr/0001-money-rounding.md. A config key that quietly means nothing
     * is worse than no key: someone will set it and believe it.
     */
    private function assertSupportedRounding(): void
    {
        $mode = $this->app['config']->get('ventpay.money.rounding');

        if ($mode !== Rounding::MODE) {
            throw new RuntimeException(
                "Unsupported rounding mode '".(is_scalar($mode) ? (string) $mode : get_debug_type($mode))
                ."'. ventPay implements '".Rounding::MODE."' only — see docs/adr/0001-money-rounding.md."
            );
        }
    }

    /**
     * A queue worker outlives the job it runs. Without this, a job that binds
     * a tenant leaves it bound — in this process and in the database session —
     * and the next job, if it forgets to bind, reads and writes as the
     * previous tenant with no error anywhere.
     *
     * `JobProcessed`/`JobFailed` fire for the sync connection too — and there
     * the job runs INSIDE the call that dispatched it, not in a worker's next
     * iteration. `VentMailMailer::send()` dispatching `SendVentMailMessage`
     * synchronously (QUEUE_CONNECTION=sync, in tests and any environment that
     * runs one by choice) found this the hard way: forgetting here cleared
     * the CALLER's own tenant out from under it, not a worker's — a
     * `Dunning\Infrastructure\DatabaseDunningProcesses::askCustomer()` caller
     * reading its own state right after came back with nothing, because the
     * mail sent from inside its `afterCommit()` had just run a job "between
     * jobs" that was, from every other point of view, still this one call.
     *
     * So only a job that actually ran on a worker counts as one having moved
     * on. Checked on the job instance (`SyncJob`) rather than the connection
     * name: `DeferredQueue extends SyncQueue` and reuses its `resolveJob()`
     * unchanged, so the in-process `deferred` driver hands back the very same
     * class — a name-based check would have to enumerate every in-process
     * driver by hand and silently miss the next one. `Queue::looping()`,
     * unaffected, is the sync-safe half of this: it fires between a real
     * worker's own iterations regardless of driver, which is exactly where
     * the release belongs.
     */
    private function releaseTenantBetweenJobs(): void
    {
        $forget = function (): void {
            $context = $this->app->make(TenantContext::class);

            if ($context->has()) {
                $context->forget();
            }
        };

        Queue::looping($forget);

        $forgetIfWorker = function (JobProcessed|JobFailed $event) use ($forget): void {
            if ($event->job instanceof SyncJob) {
                return;
            }

            $forget();
        };

        Event::listen(JobProcessed::class, $forgetIfWorker);
        Event::listen(JobFailed::class, $forgetIfWorker);
    }

    /**
     * Laravel's database session handler writes the client IP into every row,
     * and ventPay stores country codes only (CLAUDE.md 4.12). The sessions
     * table left with the users migration, so the driver could not work
     * anyway — this replaces it with a refusal that says why.
     *
     * It fires when the driver is resolved, not at boot: a console command has
     * no session, and a misconfigured .env should not stop `artisan` from
     * telling the developer what is wrong.
     */
    private function refuseDatabaseSessions(): void
    {
        $this->app->make('session')->extend('database', function (): never {
            throw new RuntimeException(
                'SESSION_DRIVER=database is not supported: it stores a raw client IP '
                .'(CLAUDE.md 4.12) and ventPay has no sessions table. Use redis.'
            );
        });
    }
}
