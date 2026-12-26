<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Mail;

use App\Modules\Platform\Domain\Contracts\MailTransport;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Mail\MailMisconfigured;
use App\Modules\Platform\Domain\Mail\MailRefused;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Support\Logging\SafeReason;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One row from `mail_dispatches`, sent through ventMail away from whatever
 * wrote the row.
 *
 * Carries the row's id AND its tenant — `tests/Contract/
 * QueuedJobConstructorsAreScalarTest.php` is why nothing more: the row is the
 * only copy of whatever a caller's `MailMessage->data` held, and a job that
 * also carried it would be a second one, sitting in Redis rather than in the
 * table this row's own retention governs. The tenant id travels because a
 * worker has none bound by default (`DeliverWebhook`'s own reason): row level
 * security on an unbound connection does not fail loudly, it shows nothing —
 * reading the row BEFORE binding the tenant used to return null and the job
 * would return in silence, leaving the row `pending` for ever with a
 * customer's address still on it. Every statement here, `failed()` included,
 * runs inside `TenantContext::runFor()`.
 *
 * The row's own id is also what is sent to ventMail as the `Idempotency-Key`:
 * a queue retry re-reads the same row and sends the same key, so a delivery
 * that ventMail already accepted is not asked for twice.
 */
final class SendVentMailMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'mail';

    public int $tries;

    public function __construct(
        public readonly string $mailDispatchId,
        public readonly string $tenantId,
        // The world the work belongs to (ADR 0004): a job without one does
        // not start, rather than guessing.
        public readonly Mode $mode,
    ) {
        $this->onQueue(self::QUEUE);
        $this->tries = (int) Config::get('ventpay.mail.ventmail.max_attempts', 5);
    }

    public function handle(DatabaseManager $database, TenantContext $tenants, MailTransport $client): void
    {
        $tenants->runFor($this->tenantId, function () use ($database, $client): void {
            /** @var object{status: string, to: string, subject: string, template: string, data: string}|null $row */
            $row = $database->connection()->table('mail_dispatches')->where('id', $this->mailDispatchId)->first();

            if ($row === null) {
                // Nothing to send and nothing to retry — replayed after the
                // row was pruned, or a ventPay-internal id that never was one.
                return;
            }

            if (! $this->mode->isLive()) {
                // The test world never mails a person (ADR 0004), and the
                // mailer already refuses to queue it — this is for a row
                // queued before that rule, or a retried job. Settled, so no
                // retry asks again.
                $database->connection()->table('mail_dispatches')
                    ->where('id', $this->mailDispatchId)
                    ->where('status', 'pending')
                    ->update(['status' => 'suppressed', 'updated_at' => Date::now(), 'data' => self::withoutLinks($row->data)]);

                Log::info('ventMail: the test world does not send mail; a queued message was suppressed.', [
                    'mail_dispatch_id' => $this->mailDispatchId,
                ]);

                return;
            }

            if ($row->status !== 'pending') {
                // Already sent, already given up on, or a concurrent attempt
                // got there first — a redelivered queue message or a re-run
                // sweep must not ask ventMail twice for a row that is
                // already settled one way or the other.
                return;
            }

            $database->connection()->table('mail_dispatches')
                ->where('id', $this->mailDispatchId)
                ->increment('attempts');

            /** @var array<string, mixed> $data */
            $data = json_decode($row->data, true) ?? [];

            $fields = [
                'from' => (string) Config::get('ventpay.mail.ventmail.from'),
                'to' => $row->to,
                'template' => $row->template,
            ];

            // ventMail renders the stored template's own subject when the
            // request names none; one given here would win over it.
            if ($row->subject !== '') {
                $fields['subject'] = $row->subject;
            }

            $links = [];

            foreach ($data as $key => $value) {
                if ($value === null || ! is_scalar($value)) {
                    continue;
                }

                $string = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;

                // A link-valued variable (`*_url`, the `withoutLinks()` / ApiLogRedaction key rule) is
                // a bearer capability — the card update link (M7.6), the document link (M7.7). ventMail
                // stores `v:*` in plaintext and echoes it into its events, log API and webhooks; the
                // `t:*` side it keeps encrypted, wipes after the send and never echoes (v1.38.1,
                // HUMAN-QUEUE #176). Its intake reads ONE `t:` field, `t:variables`, a JSON object of
                // scalars (Mailgun's convention; ventMail MailgunPayload::parseRenderVariables) — a
                // `t:<name>` field is silently dropped (v1.45.1).
                if (self::isLink((string) $key)) {
                    $links[(string) $key] = $string;

                    continue;
                }

                $fields['v:'.$key] = $string;
            }

            if ($links !== []) {
                // Never logged: it holds bearer links.
                $fields['t:variables'] = json_encode($links, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            try {
                $client->send($fields, $this->mailDispatchId);
            } catch (MailRefused $e) {
                // ventMail read the request and said no — sending the same
                // fields again asks the same question. The row records why;
                // the queue is told nothing went wrong, because as far as the
                // queue is concerned nothing did.
                $this->markFailed($database, $e);

                Log::warning('ventMail refused a mail dispatch.', [
                    'mail_dispatch_id' => $this->mailDispatchId,
                    'template' => $row->template,
                    'reason' => SafeReason::of($e),
                ]);

                return;
            } catch (MailMisconfigured $e) {
                // Not the row's fault — the credential is. Left `pending`,
                // and rethrown so the queue's own retry/backoff tries again:
                // a human fixing VENTMAIL_API_KEY is what makes the NEXT
                // attempt succeed, and marking this `failed` would hide that
                // there is nothing wrong with the request itself. The loud
                // line is what says why the retries keep not landing.
                Log::error('ventMail rejected the request as unauthenticated or forbidden.', [
                    'mail_dispatch_id' => $this->mailDispatchId,
                    'reason' => SafeReason::of($e),
                ]);

                throw $e;
            }

            $database->connection()->table('mail_dispatches')
                ->where('id', $this->mailDispatchId)
                ->update(['status' => 'sent', 'sent_at' => Date::now(), 'updated_at' => Date::now(), 'data' => self::withoutLinks($row->data)]);
        }, $this->mode);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    /**
     * The end of the line for the QUEUE — not necessarily for the row.
     *
     * Only a `MailRefused` — the request itself was wrong — marks the row
     * `failed` here: sending the identical fields again would be refused
     * the same way, so there is nothing a retry could fix.
     *
     * A `MailMisconfigured` or a `MailTemporarilyUnavailable` exhausting
     * every try means the OUTAGE outlived the backoff, not that the row is
     * done: the credential gets fixed, or ventMail comes back, and a human
     * `queue:retry`/`horizon:retry` firing `handle()` again has to find
     * something to do. Marking `failed` here — which is what the `status
     * !== 'pending'` guard in `handle()` reads — would make that retry a
     * silent no-op, and the notice it was carrying is gone for good. The
     * row is left `pending`, with only the reason recorded, and
     * `ventpay:prune-mail-dispatches`'s 2× retention ceiling is what
     * eventually ends one that never resolves.
     */
    public function failed(Throwable $e): void
    {
        app(TenantContext::class)->runFor($this->tenantId, function () use ($e): void {
            $database = app(DatabaseManager::class);

            if ($e instanceof MailRefused) {
                $this->markFailed($database, $e);
            } else {
                $this->recordLastError($database, $e);
            }
        }, $this->mode);

        Log::error('A mail dispatch could not be sent and the queue gave up.', [
            'mail_dispatch_id' => $this->mailDispatchId,
            'exception' => $e::class,
        ]);
    }

    private function markFailed(DatabaseManager $database, Throwable $e): void
    {
        $data = $database->connection()->table('mail_dispatches')->where('id', $this->mailDispatchId)->value('data');

        $database->connection()->table('mail_dispatches')
            ->where('id', $this->mailDispatchId)
            ->update([
                'status' => 'failed',
                'last_error' => SafeReason::of($e),
                'updated_at' => Date::now(),
            ] + ($data === null ? [] : ['data' => self::withoutLinks((string) $data)]));
    }

    /**
     * The row's data without its link-valued variables (keys ending in
     * `_url`), once the row is settled — sent, refused or suppressed.
     *
     * A link such as the hosted card update page's (`card_update_url`, M7.6)
     * is a bearer credential: whoever holds it can act on the customer's
     * subscription. ventMail has it once the send is accepted; ventPay has
     * no reason to keep a second copy until the prune (HUMAN-QUEUE #176 (2)).
     * The rest of the row — template, address, the plain variables — stays
     * for the record and the retention that already governs it. The same
     * key rule as `ApiLogRedaction` (keys ending in `url`).
     */
    private static function isLink(string $key): bool
    {
        return str_ends_with(strtolower($key), '_url');
    }

    private static function withoutLinks(string $json): string
    {
        $data = json_decode($json, true);

        if (! is_array($data)) {
            return $json;
        }

        foreach (array_keys($data) as $key) {
            if (is_string($key) && self::isLink($key)) {
                unset($data[$key]);
            }
        }

        return (string) json_encode($data === [] ? new \stdClass : $data, JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The reason, without the verdict — the row's `status` is left exactly
     * as it was (`pending`, almost always) so a later retry still finds
     * something to do.
     */
    private function recordLastError(DatabaseManager $database, Throwable $e): void
    {
        $database->connection()->table('mail_dispatches')
            ->where('id', $this->mailDispatchId)
            ->update([
                'last_error' => SafeReason::of($e),
                'updated_at' => Date::now(),
            ]);
    }
}
