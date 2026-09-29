<?php

declare(strict_types=1);

namespace App\Support\Logging;

use DateTimeInterface;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Throwable;

/**
 * `queue.failer`, decorated (HUMAN-QUEUE #81 a).
 *
 * Every stock provider — `database-uuids`, `database`, `file` — stores
 * `(string) $exception` in `log()`: the whole `Throwable::__toString()`,
 * message and trace both, and a `QueryException`'s message carries the
 * query's bound values. `failed_jobs` has no tenant column and no DELETE
 * grant for the application role, the same table shape the ledger and the
 * audit log use — for the same reason: nobody expects to have to scrub it.
 *
 * The payload itself is left exactly as it arrives; the job's own body is
 * a separate, already-considered decision this class does not touch.
 */
final class SafeFailedJobProvider implements CountableFailedJobProvider, FailedJobProviderInterface, PrunableFailedJobProvider
{
    public function __construct(
        private readonly FailedJobProviderInterface&CountableFailedJobProvider&PrunableFailedJobProvider $inner,
    ) {}

    public function log($connection, $queue, $payload, $exception)
    {
        return $this->inner->log($connection, $queue, $payload, self::sanitize($exception));
    }

    /**
     * @return list<int|string>
     */
    public function ids($queue = null)
    {
        return $this->inner->ids($queue);
    }

    /**
     * @return list<object>
     */
    public function all()
    {
        return $this->inner->all();
    }

    public function find($id)
    {
        return $this->inner->find($id);
    }

    public function forget($id)
    {
        return $this->inner->forget($id);
    }

    public function flush($hours = null)
    {
        $this->inner->flush($hours);
    }

    public function count($connection = null, $queue = null)
    {
        return $this->inner->count($connection, $queue);
    }

    public function prune(DateTimeInterface $before)
    {
        return $this->inner->prune($before);
    }

    /**
     * `FailedJobProviderInterface::log()` declares `\Throwable` in its own
     * phpDoc, so the reduced text travels wrapped in
     * {@see SanitizedFailureText} rather than as a plain string — every
     * stock provider then does `(string) $exception`, which resolves to
     * that wrapper's own `__toString()`: exactly the reduced text.
     */
    private static function sanitize(mixed $exception): Throwable
    {
        if (! $exception instanceof Throwable) {
            // The interface only promises a Throwable in its docblock, not
            // in an enforced type hint — a caller that already stringified
            // is not this class's problem to second-guess.
            return new SanitizedFailureText((string) $exception);
        }

        // No database cause anywhere in the chain: the full text — message
        // AND trace — is what an operator debugging a business-logic
        // failure needs, so it stays. Only the line breaks are escaped,
        // against the same forged-row shape `SafeLogTap` closes elsewhere.
        if (SafeReason::databaseCause($exception) === null) {
            return new SanitizedFailureText(EscapeLineBreaks::escape((string) $exception));
        }

        // A database cause IS in the chain: the trace and the message can
        // both carry a bound value, so the whole thing is reduced to
        // SafeReason's own class-and-SQLSTATE answer — the same reduction
        // every other stored failure reason in this repo gets.
        return new SanitizedFailureText(SafeReason::of($exception));
    }
}
