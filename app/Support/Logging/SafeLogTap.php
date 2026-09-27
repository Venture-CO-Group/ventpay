<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Logger as MonologLogger;

/**
 * One record per line, every line break escaped (HUMAN-QUEUE #69).
 *
 * The default line formatter kept raw line breaks — and turned the escaped
 * `\n` in JSON-encoded context back into real ones — so any logged string
 * could forge a log line. The decision (2026-09-27, made on the owner's
 * instruction): the JSON formatter, which gives the SIEM structured fields
 * and one record per line, with the line-break processor underneath it.
 * The price, said out loud: a stack trace is a JSON string, not a block of
 * lines, when a person reads the file by eye.
 */
final class SafeLogTap
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if (! $monolog instanceof MonologLogger) {
            // Nothing to format: a channel that is not Monolog underneath is
            // not one this tap was configured on.
            return;
        }

        foreach ($monolog->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $formatter = new SafeJsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, appendNewline: true);
                $formatter->includeStacktraces(true);
                $handler->setFormatter($formatter);
            }

            if ($handler instanceof ProcessableHandlerInterface) {
                $handler->pushProcessor(new EscapeLineBreaks);
            }
        }
    }
}
