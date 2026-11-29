<?php

namespace App\Support;

/**
 * Cells for a CSV an organizer opens in Excel or Sheets.
 *
 * Names, remarks and answers are typed by buyers. A spreadsheet runs a cell
 * that starts with = + - @ (or a tab / carriage return) as a formula, so a
 * buyer named "=HYPERLINK(…)" would put a live link — or worse — in the
 * organizer's sheet. Such text is prefixed with an apostrophe, which the
 * spreadsheet shows as plain text. Numbers (a negative amount) are left alone.
 */
final class Csv
{
    public static function cell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && ! is_numeric($value)
            && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /** @param  array<int, mixed>  $cells */
    public static function row(array $cells): array
    {
        return array_map(self::cell(...), $cells);
    }
}
