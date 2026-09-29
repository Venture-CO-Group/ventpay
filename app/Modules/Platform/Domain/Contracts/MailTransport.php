<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Mail\MailMisconfigured;
use App\Modules\Platform\Domain\Mail\MailRefused;
use App\Modules\Platform\Domain\Mail\MailTemporarilyUnavailable;

/**
 * The wire, to whichever provider is live — ventMail today.
 *
 * `SendVentMailMessage` (Application) depends on this, not on
 * `VentMailClient` (Infrastructure) directly: a job in the Application layer
 * importing an Infrastructure class is the boundary `Http → Application →
 * Domain ← Infrastructure` (CLAUDE.md) exists to stop, and the day a second
 * transport exists — a provider failover, a sandbox double — the job must not
 * need to change to take it.
 */
interface MailTransport
{
    /**
     * @param  array<string, string>  $fields  the request body — `from`,
     *                                         `to`, `subject`, `template`
     *                                         and any `v:*` variables
     * @return array{id: ?string, status: ?string}
     *
     * @throws MailRefused a 4xx that is the provider declining the request
     * @throws MailMisconfigured 401/403 — a credential problem, not a request one
     * @throws MailTemporarilyUnavailable no answer, a timeout, or throttling
     */
    public function send(array $fields, string $idempotencyKey): array;
}
