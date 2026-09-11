<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Mail\MailMessage;

/**
 * Sending mail — which ventPay does not do.
 *
 * One capability, one owner: e-mail belongs to ventMail. Until it is wired up
 * the implementation logs and raises an event, and never a "temporary" SMTP
 * client of our own.
 */
interface Mailer
{
    public function send(MailMessage $message): void;
}
