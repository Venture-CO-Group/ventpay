<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Monolog\Formatter\JsonFormatter;

/**
 * The `log` service Laravel actually resolves, with one seam closed
 * (HUMAN-QUEUE #81 b).
 *
 * `LogManager::createEmergencyLogger()` is the fallback Laravel reaches for
 * when the CONFIGURED channel itself fails to build — a broken driver name,
 * a channel that no longer exists in config, a Slack webhook URL that is not
 * a URL. It builds its handler directly, past every `tap` in
 * `config/logging.php`: no `SafeLogTap`, no `EscapeLineBreaks`, just
 * Monolog's own `LineFormatter` with inline line breaks allowed. Exactly the
 * forged-log-line shape HUMAN-QUEUE #69 closed everywhere else, reopened on
 * the one path nobody chooses to log through — the path a broken deploy
 * takes by accident.
 *
 * `formatter()` is the second half: every OTHER place `LogManager` builds a
 * handler without an explicit `formatter` config key — including inside
 * `createEmergencyLogger()` — asks this method for the default. Overriding
 * it here, rather than only `createEmergencyLogger()`, means a future
 * fallback path Laravel adds gets the safe formatter for free.
 *
 * Not `final`: the base `LogManager` is not either, and the `Log` facade's
 * `spy()`/`shouldReceive()` need Mockery to subclass whatever `Log::
 * getFacadeRoot()` returns.
 */
class SafeLogManager extends LogManager
{
    /**
     * Confirmed intentional (PR #91 review NIT), not a side effect of
     * closing the emergency-logger seam above: the parent's own default is
     * Monolog's plain-text `LineFormatter`, and this makes JSON the default
     * for every channel in `config/logging.php` that does not name its own
     * `formatter` — not only the emergency path. A channel that wants
     * something else still can, by setting `formatter` explicitly (or
     * `'default'`, to keep the handler's own); nothing here takes that
     * choice away. The reason to prefer JSON everywhere a choice was not
     * made: it is what `SafeJsonFormatter` exists to write safely, and a mix
     * of JSON and line-formatted channels would mean two log shapes for
     * whatever reads them back, one of which nobody chose on purpose.
     */
    protected function formatter()
    {
        $formatter = new SafeJsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, appendNewline: true);
        $formatter->includeStacktraces(true);

        return $formatter;
    }

    protected function createEmergencyLogger()
    {
        $logger = parent::createEmergencyLogger();

        // The formatter alone stops a raw physical line break inside a
        // context value from becoming a second log line, because JSON
        // encoding already escapes `\n` — but not the NEL/LS/PS characters
        // `EscapeLineBreaks` exists for, and not the message string before
        // it reaches the formatter at all. Same tap every other channel
        // gets, so the emergency path is a fallback in name, not a hole.
        //
        // The `instanceof` check, not a bare call: the parent's own return
        // type is the broader `Psr\Log\LoggerInterface`, and `SafeLogTap`
        // only knows how to reach into Laravel's own `Logger` for its
        // Monolog handlers. Today's implementation always returns one; this
        // is what stays true if that ever changes, rather than a runtime
        // TypeError on the one path that exists to survive a broken one.
        if ($logger instanceof Logger) {
            (new SafeLogTap)($logger);
        }

        return $logger;
    }
}
