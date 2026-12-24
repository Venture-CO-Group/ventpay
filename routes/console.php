<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\ChargingPolicy;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions as SubscriptionsContract;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The outbox is only as good as the relay that drains it. Every minute, on the
// events queue — never on the payments queue, which must stay free.
Schedule::call(fn () => app(RelayOutbox::class)->handle())
    ->everyMinute()
    ->name('ventpay:outbox-relay')
    // A short expiry: a relay killed mid-run must not hold the mutex — and so
    // stop every delivery — for hours. Two overlapping relays are safe anyway,
    // because each event is claimed with a conditional update before dispatch.
    ->withoutOverlapping(5);

// BEFORE the billing cycle, which `schedule:run` runs after it in this
// file's order: a change scheduled for a period boundary has to be applied
// before the period is billed in advance (HUMAN-QUEUE #119 (a)) — the run
// holds the bill back while one is pending, and this order saves the hour.
//
// The lifecycle moves on its own: trials end, unpaid first attempts expire,
// scheduled changes come due. Hourly, because the specification measures these
// in hours and days — a minute-by-minute sweep would be noise.
Schedule::call(function (): void {
    $subscriptions = app(SubscriptionsContract::class);
    $tenants = app(TenantContext::class);

    // Per tenant, because row level security means a query outside a tenant
    // sees nothing at all — the sweep would silently do nothing.
    // And per world (ADR 0004 §7): test always, live once real money may move.
    foreach (DB::table('tenants')->pluck('id') as $tenantId) {
        foreach (Mode::served(Config::get('ventpay.live.payments') === true) as $mode) {
            try {
                $tenants->runFor((string) $tenantId, function () use ($subscriptions): void {
                    $subscriptions->endExpiredTrials();
                    $subscriptions->endDueCancellations();
                    $subscriptions->expireIncomplete();
                    $subscriptions->applyDueSchedules();
                }, $mode);
            } catch (Throwable $e) {
                // One tenant's database error must not take the hour's sweep for
                // every tenant behind it — silently, because a scheduled job's
                // failure is one line in a log nobody reads until a customer
                // calls.
                Log::error('ventPay subscription sweep failed for one tenant.', [
                    'tenant_id' => (string) $tenantId,
                    'mode' => $mode->value,
                    'exception' => $e::class,
                ]);
            }
        }
    }
})
    ->hourly()
    ->name('ventpay:subscription-lifecycle')
    ->withoutOverlapping(30);

// Specifikáció 10.1 and HUMAN-QUEUE #73: the billing cycle — raise what is
// due, decide its tax, finalise it, make the first charge. It was never
// scheduled: every piece existed and nothing billed anybody.
//
// Hourly, because periods end at midnight in the TENANT's zone. The run is
// keyed by the hour, so an overlapping or restarted pass joins the same run;
// the lock is still there because a pass charges cards.
Schedule::command('ventpay:bill')
    ->hourly()
    ->name('ventpay:bill')
    // One server, and a lock that outlives the longest pass: the unique index
    // stops a double charge either way, but two passes over the same tenant
    // are wasted provider calls and a doubled log.
    ->onOneServer()
    ->withoutOverlapping(120);

// Specifikáció 15.1: the retry schedule, and the entitlement ladder with it.
//
// Hourly rather than daily, because an attempt is due at a time in the
// TENANT's zone and a single daily run would serve one zone well and every
// other one badly. The work is idempotent by the due time: a process whose
// attempt is not due yet is not touched, so running often costs nothing.
Schedule::command('ventpay:run-dunning')
    ->hourly()
    ->name('ventpay:run-dunning')
    // Longer than the outbox relay's: a pass talks to the provider once per
    // due process, and a slow provider must not start a second pass that
    // charges the same cards again.
    ->withoutOverlapping(30);

// Specifikáció 16.2: token lots whose day has passed.
//
// Daily, and early: a lot that expired overnight should not be spendable in
// the morning, because the customer would be using tokens that are gone and
// the ledger would carry a liability that has ended.
Schedule::command('ventpay:expire-tokens')
    ->dailyAt('04:30')
    ->name('ventpay:expire-tokens')
    ->withoutOverlapping(30);

// Specifikáció 7.3: the day's exchange rates, once a day.
//
// Late morning, in the PUBLISHER's zone — not a tenant's. The central bank
// publishes in the morning Budapest time, and asking before it has is a failed
// run with a healthy service on the other end; a tenant in Lisbon does not get
// a different day's rate from the same source. Moving this zone moves the run
// relative to the publication, not relative to anybody's working hours, and
// outside Europe it would land before the rates exist.
//
// Before the reconciliation of the previous day has any use for them, and long
// before a document needs one.
Schedule::command('ventpay:load-fx-rates')
    ->dailyAt('11:15')
    ->timezone('Europe/Budapest')
    ->name('ventpay:load-fx-rates')
    ->withoutOverlapping(30);

// Specifikáció 14.5: the provider's books against ours, every day for the day
// before. After the prune, so a run never competes with it for locks, and
// early enough that a difference reaches somebody during working hours.
//
// Daily rather than monthly because a difference found on the second is a
// question somebody can still answer from memory, and one found on the
// thirtieth is an archaeology project.
Schedule::command('ventpay:reconcile')
    ->dailyAt('04:10')
    ->name('ventpay:reconcile')
    // A run that overlaps its predecessor would ask the provider for the same
    // window twice and race itself over the same findings rows.
    ->withoutOverlapping(30)
    // Not while there is no live provider. `PAYMENTS_LIVE` is false by
    // default, and with the Null driver this command now stops with an honest
    // error — which is the right answer to somebody who ASKED, and nightly
    // white noise when nobody did. A job that is red every night teaches the
    // operator not to look at it, and this is the job whose red matters most
    // the day the switch goes up.
    //
    // A LIVE provider that cannot report stays a hard failure: that is a real
    // configuration problem, and it should wake somebody.
    // Runs whenever ventPay may charge (live, or test mode with a test-mode
    // gateway, HUMAN-QUEUE #109 b): test mode exercises reconciliation too.
    ->skip(fn (): bool => ! app(ChargingPolicy::class)->mayCharge());

// HUMAN-QUEUE #86: a charge claimed and never confirmed is an alarm, not a
// confirmation in progress. Hourly: the threshold is half an hour.
Schedule::command('ventpay:check-stuck-payments')
    ->hourlyAt(25)
    ->name('ventpay:check-stuck-payments')
    ->withoutOverlapping(30);

// HUMAN-QUEUE #62 (a)(c): stuck fiscal documents and a mismatch with the
// invoicer, both alarmed daily until a person acts. After the reconciliation
// above so the two nightly checks do not compete for the same window's
// attention, and independent of `PAYMENTS_LIVE` — a stuck or mismatched
// fiscal document is a fact about THIS system's own table, not about whether
// a live payment provider is configured, so unlike `ventpay:reconcile` it is
// never skipped.
Schedule::command('ventpay:check-fiscal')
    ->dailyAt('05:10')
    ->name('ventpay:check-fiscal')
    // A run that overlaps its predecessor would double every aggregated log
    // line for no new information.
    ->withoutOverlapping(30);

// The capture watchdog (owner decision, Tamás 2026-11-05, option A): an
// Elavon merchant-initiated renewal answered `authorized` + `isAuthorized` is
// paid, and once a day every one recorded 3–14 days ago is read back — not
// captured, voided or lapsed is an alarm. Before the working day, after the
// nightly settlement; a no-op while no tenant has such a payment in the window.
Schedule::command('ventpay:check-captures', ['elavon'])
    ->dailyAt('05:45')
    ->name('ventpay:check-captures')
    ->withoutOverlapping(60);

// Connect V4b (ADR 0012 12.): a merchant charge or refund with no answer is
// asked again with its own key while the provider remembers it (24 hours);
// every quarter hour keeps that window wide. The daily reconciliation reads
// ventPay's own merchant payments back in case an event never came (risk 4).
Schedule::command('ventpay:sweep-merchant-payments')
    ->everyFifteenMinutes()
    ->name('ventpay:sweep-merchant-payments')
    // A run's provider calls may outlast fifteen minutes; the lock must
    // outlast the run, or a second sweeper replays alongside it.
    ->withoutOverlapping(60);

// Connect V7b (ADR 0012 8.): the merchants' invoices that are due — retries,
// claims that lapsed, PDFs not yet archived. The events start each document;
// this is what finishes the ones a provider outage interrupted.
Schedule::command('ventpay:sweep-merchant-invoices')
    ->everyFiveMinutes()
    ->name('ventpay:sweep-merchant-invoices')
    ->withoutOverlapping(30);

// v1.35.0: a succeeded merchant payment with no fiscal document after the grace
// window lost its event — it gets its document through the same idempotent
// opening (HUMAN-QUEUE #155 (3)). Hourly, off the quarter hours the payment
// sweeper takes; bounded per run, so a backlog drains over several.
Schedule::command('ventpay:reconcile-merchant-invoices')
    ->hourlyAt(40)
    ->name('ventpay:reconcile-merchant-invoices')
    ->withoutOverlapping(60);

Schedule::command('ventpay:reconcile-merchant-payments')
    ->dailyAt('05:55')
    ->name('ventpay:reconcile-merchant-payments')
    ->withoutOverlapping(60);

// The raw provider events have a retention period too, and the application
// role cannot enforce it — no DELETE grant, deliberately.
Schedule::command('ventpay:prune-gateway-events')
    ->weeklyOn(1, '03:40')
    ->name('ventpay:prune-gateway-events');

// Elavon's pull feed (owner decision, 2026-11-01): the primary notification
// channel — a push endpoint disables itself after four failed deliveries.
// Into the same pipeline as a pushed webhook; a no-op while no tenant has an
// active Elavon account or a live object on one (v1.24.0).
Schedule::command('ventpay:poll-gateway-notifications', ['elavon'])
    ->everyFiveMinutes()
    ->name('ventpay:poll-gateway-notifications')
    ->withoutOverlapping(10);

// Live events held while live payments were off (HUMAN-QUEUE #136 (b)),
// queued within the hour of the switch coming back on. A no-op until then.
Schedule::command('ventpay:process-held-live-events')
    ->hourlyAt(25)
    ->name('ventpay:process-held-live-events')
    ->withoutOverlapping(30);

// The kernel's working data has a retention period, and this is what ends it.
// On the owner connection: the application role has no DELETE on these tables,
// and it should not get one just to enable a prune.
Schedule::command('ventpay:prune-kernel')->dailyAt('03:20')->name('ventpay:prune-kernel');

// HUMAN-QUEUE #81 (a): `failed_jobs` has a retention period too, and nothing
// scheduled a pruning command for it — an unscheduled prune is a table that
// grows forever. Laravel's own `queue:prune-failed` was scheduled here first
// (PR #91 review S4) and cannot run on this database: it resolves the
// connection from `config('queue.failed.database')`, the application role,
// which has no DELETE on `failed_jobs` — the same reason `ventpay:prune-
// kernel` runs on the owner connection rather than granting one.
// `ventpay:prune-failed-jobs` is that command's own equivalent for this one
// table.
Schedule::command('ventpay:prune-failed-jobs')
    ->dailyAt('03:30')
    ->name('ventpay:prune-failed-jobs');

// M6 ventMail activation review: `mail_dispatches` has a retention period
// too, and it is personal data by construction — the recipient address and
// the template's own variables — unlike this command's siblings above. On
// the owner connection for the same reason: no DELETE grant, deliberately.
Schedule::command('ventpay:prune-mail-dispatches')
    ->dailyAt('03:35')
    ->name('ventpay:prune-mail-dispatches');

// Connect V5a: a hosted onboarding's return address, emptied once the link
// and its page nonce can no longer use it (GDPR).
Schedule::command('ventpay:prune-onboarding-return-urls')
    ->hourlyAt(25)
    ->name('ventpay:prune-onboarding-return-urls');

// The Null invoicer's previews (deploy-test-mode): pseudonymous, 90 days.
Schedule::command('ventpay:prune-invoice-previews')
    ->dailyAt('03:40')
    ->name('ventpay:prune-invoice-previews');

// ADR 0003, owner decision 2026-10-01: an abandoned wizard setup's free-text
// reason does not live forever either. On the APPLICATION connection — see
// the command's own docblock for why this one differs from its siblings
// above.
Schedule::command('ventpay:prune-integration-abandon-reasons')
    ->dailyAt('03:37')
    ->name('ventpay:prune-integration-abandon-reasons');

// M6.6d: token movements that net to zero, folded into an opening row
// (HUMAN-QUEUE #54). Every balance stays; the check runs inside the fold.
Schedule::command('ventpay:compact-tokens')
    ->monthlyOn(3, '03:50')
    ->name('ventpay:compact-tokens')
    ->onOneServer()
    ->withoutOverlapping(120);

// M6.6b: the eight-year horizon — audit rows and archived invoice PDFs past
// the fiscal retention (HUMAN-QUEUE #10, #12, #50). Monthly: the line moves
// once a year, and a month late is still inside the law.
Schedule::command('ventpay:prune-fiscal', ['--force'])
    ->monthlyOn(2, '03:40')
    ->name('ventpay:prune-fiscal')
    ->onOneServer()
    ->withoutOverlapping(120);

// v1.36.0: the merchant fiscal documents' end of life (ten years, owner
// decision; BACKLOG V7b-utó): past `retain_until` the buyer snapshot and the PDF
// go, the skeleton stays; stale guest billing details go. Beside the platform
// prune and on the same owner connection — which the `ops` container carries
// (docs/elesitesi-lepesek.md 6.).
Schedule::command('ventpay:prune-merchant-fiscal', ['--force'])
    ->monthlyOn(2, '03:50')
    ->name('ventpay:prune-merchant-fiscal')
    ->onOneServer()
    ->withoutOverlapping(120);

// The reporting copy of the balances. Fifteen minutes is a deliberate choice:
// the authoritative answer is always a sum over the journal (Ledger::balance),
// and this snapshot exists so a report does not pay for that sum — it carries
// its own refreshed_at, so a reader can see the age instead of assuming none.
Schedule::command('ventpay:refresh-ledger-balances')
    ->everyFifteenMinutes()
    ->name('ventpay:ledger-balances')
    // Concurrently or not, two overlapping refreshes are pure waste: the
    // second would wait for the first and then rebuild the same rows.
    ->withoutOverlapping(30);

// Specifikáció 19.2: the deliveries that are due, every minute. Its own name
// and its own lock, because a sweep that overlaps itself would attempt the
// same delivery twice and count two attempts for one outage.
Schedule::command('ventpay:deliver-webhooks')
    ->everyMinute()
    ->name('ventpay:deliver-webhooks')
    ->withoutOverlapping(5);

// Period-end revaluation of the open foreign-currency positions (ADR 0011,
// owner decision 2026-10-15), for the balance-sheet date: the previous year's
// last day — early on 1 January, so the positions are those of the date (the
// command also leaves out lots opened after it); the year's last quotation is
// in by then. Idempotent per day.
Schedule::command('ventpay:revalue-fx')
    ->yearlyOn(1, 1, '02:30')
    ->name('ventpay:revalue-fx')
    ->withoutOverlapping(60);
