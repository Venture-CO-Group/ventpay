<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;

/**
 * The JSON formatter with the characters JSON leaves raw made visible in its
 * finished output (HUMAN-QUEUE #69).
 *
 * The processor escapes strings in the record, but exceptions, Stringable
 * values and objects are normalised by the formatter AFTER it — and Monolog
 * encodes with JSON_UNESCAPED_UNICODE, which leaves NEL (U+0085), the other
 * C1 characters, U+2028/U+2029 and the bidi overrides raw. Those only occur
 * inside JSON strings, where a \uXXXX escape is the same character to any
 * JSON reader and no line break to a line reader.
 */
final class SafeJsonFormatter extends JsonFormatter
{
    public function format(LogRecord $record): string
    {
        return (string) preg_replace_callback(
            '/[\x{80}-\x{9F}\x{2028}\x{2029}\x{202A}-\x{202E}]/u',
            fn (array $m): string => sprintf('\\u%04x', mb_ord($m[0])),
            parent::format($record),
        );
    }
}
