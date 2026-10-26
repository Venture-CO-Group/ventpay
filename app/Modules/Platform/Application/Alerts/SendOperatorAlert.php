<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Alerts;

use App\Modules\Platform\Domain\Contracts\MailTransport;
use App\Modules\Platform\Domain\Mail\MailMisconfigured;
use App\Modules\Platform\Domain\Mail\MailRefused;
use App\Support\Logging\SafeReason;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One operator alert, sent through ventMail (MailOperatorAlerts decided it
 * should go).
 *
 * Scalars only, and no address: the recipient is read from configuration when
 * the job runs, so the queue never holds one. The ventMail template
 * `ventpay.operator_alert` (HUMAN-QUEUE #99) renders it from the `v:*`
 * variables — identifiers, a time and the admin's address, nothing else.
 */
final class SendOperatorAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'mail';

    public int $tries;

    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly ?string $reference,
        public readonly ?string $tenantId,
        public readonly ?string $mode,
        public readonly string $occurredAt,
        public readonly string $idempotencyKey,
    ) {
        $this->onQueue(self::QUEUE);
        $this->tries = (int) Config::get('ventpay.mail.ventmail.max_attempts', 5);
    }

    public function handle(MailTransport $transport): void
    {
        $to = (string) Config::get('ventpay.alerts.email', '');

        if ($to === '') {
            return;
        }

        $fields = [
            'from' => (string) Config::get('ventpay.mail.ventmail.from'),
            'to' => $to,
            'subject' => sprintf('[ventPay] %s: %s (%s)', $this->kind === 'scheduled_task_failed' ? 'job failed' : 'alarm', $this->name, $this->mode ?? 'deployment'),
            'template' => (string) Config::get('ventpay.alerts.template', 'ventpay.operator_alert'),
            'v:alert_kind' => $this->kind,
            'v:alert_name' => $this->name,
            'v:reference' => (string) $this->reference,
            'v:tenant_id' => (string) $this->tenantId,
            'v:mode' => (string) $this->mode,
            'v:occurred_at' => $this->occurredAt,
            'v:admin_url' => (string) Config::get('app.url'),
        ];

        try {
            $transport->send($fields, $this->idempotencyKey);
        } catch (MailRefused $e) {
            // The request itself was refused: sending it again is refused the
            // same way. The log line the alert came from is still there.
            Log::warning('ventMail refused an operator alert.', ['alert' => $this->name, 'reason' => SafeReason::of($e)]);
        } catch (MailMisconfigured $e) {
            Log::error('ventMail rejected an operator alert as unauthenticated or forbidden.', ['alert' => $this->name, 'reason' => SafeReason::of($e)]);

            throw $e;
        }
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function failed(Throwable $e): void
    {
        Log::error('An operator alert could not be mailed and the queue gave up.', [
            'alert' => $this->name,
            'kind' => $this->kind,
            'exception' => $e::class,
        ]);
    }
}
