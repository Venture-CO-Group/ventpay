<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Mail;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Mail\MailRefused;
use App\Modules\Platform\Infrastructure\Mail\VentMailClient;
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
 * Carries the row's id and nothing else — `tests/Contract/
 * QueuedJobConstructorsAreScalarTest.php` is why: the row is the only copy of
 * whatever a caller's `MailMessage->data` held, and a job that also carried
 * it would be a second one, sitting in Redis rather than in the table this
 * row's own retention governs.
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

    public function __construct(public readonly string $mailDispatchId)
    {
        $this->onQueue(self::QUEUE);
        $this->tries = (int) Config::get('ventpay.mail.ventmail.max_attempts', 5);
    }

    public function handle(DatabaseManager $database, TenantContext $tenants, VentMailClient $client): void
    {
        /** @var object{tenant_id: string, to: string, subject: string, template: string, data: string}|null $row */
        $row = $database->connection()->table('mail_dispatches')->where('id', $this->mailDispatchId)->first();

        if ($row === null) {
            // Nothing to send and nothing to retry — replayed after the row
            // was pruned, or a ventPay-internal id that never was one.
            return;
        }

        $database->connection()->table('mail_dispatches')
            ->where('id', $this->mailDispatchId)
            ->increment('attempts');

        // A worker is not a request: nothing bound the tenant before this,
        // and row level security means an unbound job sees nothing at all.
        // runFor restores whatever was bound before, including when the
        // callback throws.
        $tenants->runFor($row->tenant_id, function () use ($database, $client, $row): void {
            /** @var array<string, mixed> $data */
            $data = json_decode($row->data, true) ?? [];

            $fields = [
                'from' => (string) Config::get('ventpay.mail.ventmail.from'),
                'to' => $row->to,
                'subject' => $row->subject,
                'template' => $row->template,
            ];

            foreach ($data as $key => $value) {
                if ($value === null || ! is_scalar($value)) {
                    continue;
                }

                $fields['v:'.$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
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
            }

            $database->connection()->table('mail_dispatches')
                ->where('id', $this->mailDispatchId)
                ->update(['status' => 'sent', 'sent_at' => Date::now(), 'updated_at' => Date::now()]);
        });
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    /**
     * The end of the line for the queue — the row is still `pending` until
     * this runs, and still carries the same id, so a stuck ventMail outage
     * can be replayed by hand once it is over.
     */
    public function failed(Throwable $e): void
    {
        $this->markFailed(app(DatabaseManager::class), $e);

        Log::error('A mail dispatch could not be sent and the queue gave up.', [
            'mail_dispatch_id' => $this->mailDispatchId,
            'exception' => $e::class,
        ]);
    }

    private function markFailed(DatabaseManager $database, Throwable $e): void
    {
        $database->connection()->table('mail_dispatches')
            ->where('id', $this->mailDispatchId)
            ->update([
                'status' => 'failed',
                'last_error' => SafeReason::of($e),
                'updated_at' => Date::now(),
            ]);
    }
}
