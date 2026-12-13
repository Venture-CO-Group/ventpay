<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Mail;

use App\Modules\Platform\Application\Mail\SendVentMailMessage;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Mail\MailMessage;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ventMail, live.
 *
 * `send()` never calls ventMail itself: it writes one row — the record of
 * what should go out — and queues `SendVentMailMessage` to do the calling.
 * That is what keeps a ventMail outage from costing the caller anything more
 * than the write: `DatabaseDunningProcesses::askCustomer()` already calls
 * this from inside `afterCommit()`, so by the time this method runs the
 * decision to notify is already durable, and a slow or unreachable ventMail
 * must not make the caller — a request, or a dunning sweep working through a
 * tenant's whole book — wait on it.
 *
 * Requires a bound tenant (`TenantContext::id()` throws otherwise): every
 * caller today runs inside one, and a mail with no tenant would be a row an
 * RLS policy can never show anybody again.
 */
final readonly class VentMailMailer implements Mailer
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function send(MailMessage $message): void
    {
        // The test world never mails a person (ADR 0004 §Integrációk): a test
        // customer's address may well be a real one. Logged as the null
        // mailer logs, whatever VENTMAIL_ENABLED says.
        if (! $this->tenants->mode()->isLive()) {
            Log::info('ventMail: the test world does not send mail; suppressed.', [
                'template' => $message->template,
            ]);

            return;
        }

        $tenantId = $this->tenants->id();
        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            // Nested, so a unique violation takes back only this insert. A
            // violation poisons the whole transaction in Postgres, and this
            // one shares its transaction with whatever state change is
            // being announced — losing that to an expected duplicate would
            // undo the very thing the caller is telling ventMail about.
            $this->database->connection()->transaction(
                fn () => $this->database->connection()->table('mail_dispatches')->insert([
                    'id' => $id,
                    'tenant_id' => $tenantId,
                    'to' => $message->to,
                    // The column is NOT NULL; '' means "the template's own
                    // subject", and the sending job then sends none.
                    'subject' => $message->subject ?? '',
                    'template' => $message->template,
                    // Substitute rather than fail: a stray latin-1 byte in a
                    // caller's data must not roll back the state change this
                    // send is announcing.
                    'data' => (string) json_encode($message->data, JSON_INVALID_UTF8_SUBSTITUTE),
                    'idempotency_key' => $message->idempotencyKey,
                    'subject_ref' => $message->subjectRef,
                    'status' => 'pending',
                    'attempts' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
            );
        } catch (UniqueConstraintViolationException) {
            // A caller-supplied idempotency key already has a row: a repeat
            // describing the same logical notification, not a second one to
            // send. The first row's own job carries it.
            return;
        }

        // afterCommit(): belt and suspenders around `DatabaseDunningProcesses
        // ::askCustomer()` already calling this from inside its own
        // `afterCommit()` — a caller that does not wrap `send()` in one gets
        // the same guarantee for free, and a caller that does gets it twice,
        // which costs nothing.
        SendVentMailMessage::dispatch($id, $tenantId, $this->tenants->mode())->afterCommit();
    }
}
