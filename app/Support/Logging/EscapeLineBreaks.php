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

    private const MASK_ON_FAILURE = '[unescapable]';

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
        //
        // Byte-oriented, not `/u` (PR #91 review S1, second round — the same
        // failure `LuhnCardNumber::CLUSTER_SHAPE` had): `preg_replace_
        // callback()` with `/u` returns `null` on a single invalid UTF-8
        // byte ANYWHERE in `$value`, and the old `(string) null` cast turned
        // that into an empty string — silently discarding the entire
        // message, not just failing to escape it. `SafeReason::of()` and
        // `::fullText()` both call this after `LuhnCardNumber::maskValid()`,
        // so a PAN that the earlier fix DID mask correctly was still
        // reaching neither the log nor the console: it was reaching
        // nothing, an equally silent failure for a differently urgent
        // reason. Each byte range below is one exact, hand-verified UTF-8
        // encoding (`\xC2\x80`-`\xC2\x9F` for U+0080-U+009F, `\xE2\x80\xAA`-
        // `\xE2\x80\xAE` for U+202A-U+202E) — matched as bytes, so a
        // malformed sequence ELSEWHERE in the string cannot make the whole
        // pattern fail, and `mb_ord()` still decodes the (well-formed, by
        // construction) matched bytes correctly.
        $escaped = preg_replace_callback(
            '/\xC2[\x80-\x9F]|\xE2\x80[\xAA-\xAE]/',
            fn (array $m): string => sprintf('\\u%04x', mb_ord($m[0])),
            $value,
        );

        // Fail closed if even THIS fails (PR #91 review S1, second round):
        // a value this function could not vouch for as free of a forged line
        // break or a bidi override must not be handed back verbatim either.
        return $escaped ?? self::MASK_ON_FAILURE;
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
