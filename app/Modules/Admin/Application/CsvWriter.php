<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

/**
 * One CSV line, safely (UI v2 U5).
 *
 * THE FILE IS OPENED IN A SPREADSHEET, and a spreadsheet runs a cell that
 * starts with `=`, `+`, `-` or `@` as a formula (OWASP "CSV injection"; a tab
 * or carriage return in front hides the same thing from a quick look). A
 * customer chose the name in that cell. So every TEXT cell starting with one
 * of those gets a leading apostrophe — which the spreadsheet swallows and
 * shows nothing for.
 *
 * INTEGERS ARE NOT TEXT. A minor-unit column of -1500 is a number a
 * bookkeeper sums, and an int can carry nothing but digits and a minus; the
 * type decides, so an escaped "'-1500" can never end up where a number was.
 * A float is refused outright (the first prohibition: not in a file either).
 */
final class CsvWriter
{
    /** UTF-8 byte-order mark: without it Excel reads Hungarian accents as mojibake. */
    public const BOM = "\xEF\xBB\xBF";

    /** @param list<string|int|bool|null> $cells */
    public static function line(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells))."\r\n";
    }

    public static function escape(string $text): string
    {
        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }

    private static function cell(mixed $cell): string
    {
        // `array_map` calls this in weak mode, where 1.5 would quietly become "1.5":
        // the type has to be checked by hand, not left to the signature.
        if (! is_string($cell) && ! is_int($cell) && ! is_bool($cell) && $cell !== null) {
            throw new \LogicException('A CSV cell is a string, an integer, a boolean or null — never a float or an object.');
        }

        if (is_int($cell)) {
            return (string) $cell;
        }

        if (is_bool($cell)) {
            return $cell ? 'true' : 'false';
        }

        $text = self::escape((string) $cell);

        return preg_match('/[",\r\n]/', $text) === 1 ? '"'.str_replace('"', '""', $text).'"' : $text;
    }
}
