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

    /**
     * Runs on the DEFAULT (app-role) connection, which has no DELETE on
     * `failed_jobs` (PR #91 review S2) — so this throws, every time, on
     * this database. `queue:forget` and `queue:retry` (which calls this
     * after a successful push) must not be run here; use
     * `ventpay:forget-failed-job` / `ventpay:retry-failed-jobs`, which run
     * the delete on the owner connection instead.
     */
    public function forget($id)
    {
        return $this->inner->forget($id);
    }

    /**
     * Same DELETE-less connection as `forget()` above (PR #91 review S2) —
     * `queue:flush` must not be run here either; `ventpay:prune-failed-jobs`
     * is the sanctioned bulk delete, on a retention window rather than an
     * hour count.
     */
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

        // `SafeReason::fullText()` (PR #91 review S3): the full text —
        // every message in the chain, file:line frames only — is what an
        // operator debugging a business-logic failure needs, so it stays,
        // but a message is not guaranteed free of a URL credential or an
        // embedded PAN either. A database cause anywhere in the chain still
        // reduces the whole thing to `SafeReason::of()`'s own
        // class-and-SQLSTATE answer, same as every other stored failure
        // reason in this repo.
        return new SanitizedFailureText(SafeReason::fullText($exception));
    }
}
