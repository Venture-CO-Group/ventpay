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

        // Credentials written into a URL (user:pass@host), then its query string.
        $message = (string) preg_replace('#(https?://)[^/@\s"\']+@#i', '$1[credentials removed]@', $e->getMessage());
        $message = (string) preg_replace('#(https?://[^\s?"\']+)\?[^\s"\']*#i', '$1?[query removed]', $message);
        $message = LuhnCardNumber::maskValid($message);

        return mb_substr(EscapeLineBreaks::escape($message), 0, self::LIMIT);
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
}
