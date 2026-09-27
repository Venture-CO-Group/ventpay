<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Every line terminator in a log record, made visible (HUMAN-QUEUE #69).
 *
 * The message, the context and the extra fields, all the way down. A reason
 * copied from an exception, a key from a consuming app, a value a user typed:
 * any of them carrying a line break could write a second, forged line that a
 * SIEM reads as its own record. CR and LF, and the ones a naive escape misses
 * — NEL (U+0085), LINE SEPARATOR (U+2028) and PARAGRAPH SEPARATOR (U+2029).
 *
 * Underneath the JSON formatter as well: JSON escapes CR and LF on its own,
 * but not NEL, and a reader that splits on Unicode line breaks would still
 * see two records.
 */
final class EscapeLineBreaks implements ProcessorInterface
{
    private const TERMINATORS = [
        "\r" => '\\r',
        "\n" => '\\n',
        "\u{85}" => '\\u0085',
        "\u{2028}" => '\\u2028',
        "\u{2029}" => '\\u2029',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::escape($record->message),
            context: self::walk($record->context),
            extra: self::walk($record->extra),
        );
    }

    public static function escape(string $value): string
    {
        $value = strtr($value, self::TERMINATORS);

        // The rest of the C1 range (U+009B is a terminal's CSI) and the
        // bidirectional overrides that make a line read as something else.
        return (string) preg_replace_callback(
            '/[\x{80}-\x{9F}\x{202A}-\x{202E}]/u',
            fn (array $m): string => sprintf('\\u%04x', mb_ord($m[0])),
            $value,
        );
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private static function walk(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $values[$key] = self::escape($value);
            } elseif (is_array($value)) {
                $values[$key] = self::walk($value);
            }
        }

        return $values;
    }
}
