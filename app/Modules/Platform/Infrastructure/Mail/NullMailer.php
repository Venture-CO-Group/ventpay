<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Mail;

use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Mail\MailMessage;
use Psr\Log\LoggerInterface;

/**
 * Logs what ventMail would have sent, and sends nothing.
 *
 * The log line carries the template and the subject, never the recipient: a
 * log is not a place to keep addresses, and "just for debugging" is how a log
 * becomes a personal data store.
 *
 * Suppressed messages are also kept in memory, so a test can assert what the
 * system would have told the customer — behaviour that otherwise disappears
 * the moment a real mailer arrives. Not a domain event: those go through the
 * outbox, and a notice that nothing happened has no business being delivered
 * to other systems. Scoped, so the list dies with the request or the job.
 *
 * @phpstan-type Suppressed list<MailMessage>
 */
final class NullMailer implements Mailer
{
    /**
     * How many suppressed messages are kept. A dunning run would otherwise
     * hold every recipient address of the batch in memory, where a crash
     * report or a core dump can carry them out.
     *
     * The buffer exists for tests. A real ventMail adapter has no business
     * inheriting it — when one arrives, this class and its recorder go.
     */
    private const KEEP = 50;

    /** @var list<MailMessage> */
    private array $suppressed = [];

    public function __construct(private readonly LoggerInterface $log) {}

    public function send(MailMessage $message): void
    {
        $this->log->info('TODO: ventMail — mail suppressed, no mailer is wired up.', [
            'template' => $message->template,
            'subject' => $message->subject,
        ]);

        $this->suppressed[] = $message;

        if (count($this->suppressed) > self::KEEP) {
            array_shift($this->suppressed);
        }
    }

    /**
     * @return list<MailMessage>
     */
    public function suppressed(): array
    {
        return $this->suppressed;
    }
}
