<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Mail\MailMessage;

/**
 * Sending mail — which ventPay does not do.
 *
 * One capability, one owner: e-mail belongs to ventMail. Until it is wired up
 * the implementation logs and keeps what it would have sent, and never a
 * "temporary" SMTP client of our own.
 *
 * A subject line is written by the caller: keep personal data out of it, the
 * way the log line does.
 */
interface Mailer
{
    public function send(MailMessage $message): void;
}
