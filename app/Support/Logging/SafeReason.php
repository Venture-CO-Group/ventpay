<?php

declare(strict_types=1);

namespace App\Support\Logging;

use App\Support\Security\LuhnCardNumber;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * What may be said about a failure in a log line or a stored reason
 * (HUMAN-QUEUE #69).
 *
 * `$e->getMessage()` written straight into a log or a column was the second
 * way personal data reached them: a database exception's message carries the
 * bound values, and the driver's own can too ("Key (email)=(…) already
 * exists"); a connection error carries the full URL, with any token in its
 * query string. Here:
 *
 * - anything with a database exception in its chain — a QueryException, or
 *   a PDOException such as the DeadlockException Laravel wraps one in — is
 *   reduced to its class and SQLSTATE;
 * - anything else keeps its message, with URL query strings removed, an
 *   embedded card number masked (HUMAN-QUEUE #96 e — see LuhnCardNumber for
 *   why Luhn, not shape alone, decides), line breaks made visible and the
 *   length capped.
 */
final class SafeReason
{
    private const LIMIT = 300;

    public static function of(Throwable $e): string
    {
        $database = self::databaseCause($e);

        if ($database !== null) {
            return $e::class.' (SQLSTATE '.(string) $database->getCode().')';
        }

        return mb_substr(EscapeLineBreaks::escape(self::scrub($e->getMessage())), 0, self::LIMIT);
    }

    /**
     * The full diagnostic text for a failure that is NOT a database
     * exception (HUMAN-QUEUE #81, PR #91 review S3) — every message in the
     * chain (`getPrevious()`, walked the same way PHP's own
     * `Exception::__toString()` does), each one put through the same
     * URL-credential/query removal and Luhn PAN masking `of()` applies to a
     * single line, followed by file:line frames only from the OUTERMOST
     * exception's own trace.
     *
     * Never the raw `Throwable::getTraceAsString()` or `(string) $exception`
     * text: both print a frame's own arguments whenever
     * `zend.exception_ignore_args` is off (a development machine, a worker
     * started outside the shipped image) — exactly the value this class
     * exists to keep out.
     *
     * NOT length-capped, unlike `of()`: this is the full diagnostic an
     * operator debugging a business-logic failure needs — a failed job row,
     * a Horizon entry, a queue worker's own console — read once, not a
     * repeated per-line log reason.
     *
     * A database exception ANYWHERE in the chain still reduces the WHOLE
     * thing to `of()`'s own class-and-SQLSTATE answer: the same reduction
     * every other stored failure reason in this repo gets, because a
     * database cause deep in the chain still means a bound value could be
     * sitting in a message alongside it.
     */
    public static function fullText(Throwable $e, int $traceFrames = 20): string
    {
        if (self::databaseCause($e) !== null) {
            return self::of($e);
        }

        $lines = [];

        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $lines[] = $current::class.': '.self::scrub($current->getMessage());
        }

        foreach (array_slice($e->getTrace(), 0, $traceFrames) as $frame) {
            $lines[] = '  '.($frame['file'] ?? '?').':'.($frame['line'] ?? '?');
        }

        return EscapeLineBreaks::escape(implode("\n", $lines));
    }

    /**
     * The first database exception in the chain, if there is one.
     */
    public static function databaseCause(Throwable $e): ?Throwable
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof QueryException || $current instanceof PDOException) {
                return $current;
            }
        }

        return null;
    }

    /**
     * Credentials written into a URL (`user:pass@host`), then its query
     * string, then any embedded, Luhn-valid card number — the one scrub
     * both `of()` and `fullText()` apply to a single message, extracted so
     * neither has to repeat it (PR #91 review S3).
     */
    private static function scrub(string $message): string
    {
        $message = (string) preg_replace('#(https?://)[^/@\s"\']+@#i', '$1[credentials removed]@', $message);
        $message = (string) preg_replace('#(https?://[^\s?"\']+)\?[^\s"\']*#i', '$1?[query removed]', $message);

        return LuhnCardNumber::maskValid($message);
    }
}
