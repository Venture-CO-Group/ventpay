<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Alerts;

use App\Modules\Platform\Application\Alerts\SendOperatorAlert;
use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Operator alerts by e-mail, through ventMail (owner decision D3, 2026-10-26;
 * HUMAN-QUEUE #26, #99, #60 (b)).
 *
 * What goes: the outbox alarms on `ventpay.alerts.mail_alarms` (the five of
 * #26, and the token order paid but not credited, #88), every failed
 * scheduled job, and every outbox event the relay dead-letters (#94 c). Live-world alarms only, unless
 * `VENTPAY_ALERT_TEST_WORLD` says otherwise — the test world's alarms are
 * rehearsals. The log line each of these already writes stays the contract;
 * this is an addition beside it.
 *
 * Two brakes, both in the cache (Redis in production, atomic `add`): the same
 * alert — kind, name, tenant, world — goes once per window
 * (`VENTPAY_ALERT_DEDUP_MINUTES`), and at most `VENTPAY_ALERT_MAX_PER_HOUR`
 * mails go in an hour across all of them. A storm of alarms is one problem,
 * and a hundred mails about it bury the second.
 *
 * Without a recipient, or with ventMail off, the log is the only trace
 * (TODO ventMail until it is switched on). The send itself is a queued job:
 * ventMail being slow or down never holds the caller.
 */
final readonly class MailOperatorAlerts implements OperatorAlerts
{
    private const LIMITER = 'ventpay:operator-alert-mail';

    public function raise(OperatorAlert $alert): void
    {
        try {
            $this->send($alert);
        } catch (Throwable $e) {
            Log::warning('An operator alert could not be queued for e-mail.', [
                'alert' => $alert->name,
                'kind' => $alert->kind,
                'exception' => $e::class,
            ]);
        }
    }

    private function send(OperatorAlert $alert): void
    {
        if ($alert->kind === OperatorAlert::OUTBOX_ALARM) {
            /** @var list<string> $mailed */
            $mailed = Config::get('ventpay.alerts.mail_alarms', []);

            if (! in_array($alert->name, $mailed, true)) {
                return;
            }

        }

        // A world's alarms and dead letters: the live world's, unless the
        // test world's rehearsals are asked for too.
        if (in_array($alert->kind, [OperatorAlert::OUTBOX_ALARM, OperatorAlert::OUTBOX_DEAD_LETTER, OperatorAlert::TOKEN_ORDER], true)
            && $alert->mode !== 'live' && ! (bool) Config::get('ventpay.alerts.test_world', false)) {
            return;
        }

        $context = ['alert' => $alert->name, 'kind' => $alert->kind, 'reference' => $alert->reference, 'tenant_id' => $alert->tenantId];

        if ((string) Config::get('ventpay.alerts.email', '') === '') {
            Log::info('Operator alert not mailed: VENTPAY_ALERT_EMAIL is empty (log only).', $context);

            return;
        }

        if (! (bool) Config::get('ventpay.family.ventmail_enabled') || Config::get('ventpay.mail.driver') !== 'ventmail') {
            Log::info('TODO: ventMail — operator alert not mailed, ventMail is not switched on (log only).', $context);

            return;
        }

        $window = max(1, (int) Config::get('ventpay.alerts.dedup_minutes', 60)) * 60;
        // A dead letter is one event: each its own mail (the hourly cap still holds).
        $identity = hash('sha256', implode('|', [$alert->kind, $alert->name, $alert->tenantId ?? '-', $alert->mode ?? '-',
            $alert->kind === OperatorAlert::OUTBOX_DEAD_LETTER ? ($alert->reference ?? '-') : '-']));

        $dedupKey = 'ventpay:operator-alert:'.$identity;

        if (! Cache::add($dedupKey, true, $window)) {
            Log::info('Operator alert already mailed in this window; not mailed again.', $context);

            return;
        }

        $allowed = RateLimiter::attempt(self::LIMITER, max(1, (int) Config::get('ventpay.alerts.max_per_hour', 20)), fn (): bool => true, 3600);

        if ($allowed === false) {
            // Not this window's mail after all: the next occurrence may try again.
            Cache::forget($dedupKey);
            Log::warning('Operator alert not mailed: the hourly rate limit is reached (log only).', $context);

            return;
        }

        $now = Date::now();
        // Derived, never random: the same alert in the same window is the
        // same message to ventMail, so a queue retry is not a second mail.
        $key = 'alert:'.substr($identity, 0, 32).':'.intdiv($now->getTimestamp(), $window);

        try {
            SendOperatorAlert::dispatch(
                $alert->kind,
                $alert->name,
                $alert->reference,
                $alert->tenantId,
                $alert->mode,
                $now->toIso8601ZuluString(),
                $key,
            );
        } catch (Throwable $e) {
            // Not queued: the window must not stay silenced by a mail that never went.
            Cache::forget($dedupKey);

            throw $e;
        }
    }
}
