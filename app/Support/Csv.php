<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Text a stranger typed, on its way into a spreadsheet (§14).
 *
 * A guest's name comes from the public booking form. Written raw into a
 * CSV, a name that begins with = + - or @ is a formula to Excel and
 * LibreOffice: it runs — or shows a link that looks like part of the
 * sheet — when the hotelier or their accountant opens the export.
 */
final class Csv
{
    /**
     * A cell that is always read as text. A leading apostrophe is the
     * spreadsheet's own way of saying so, and is not shown in the cell.
     */
    public static function text(?string $value): string
    {
        $value = (string) $value;

        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', ltrim($value, " \u{00A0}")) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
