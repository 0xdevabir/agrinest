<?php

namespace App\Support;

/** CSV helpers shared by exports. */
class Csv
{
    /** Stops a spreadsheet running a value (a farm named "=cmd()") as a formula; same rule as the audit export. */
    public static function cell(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /** @param resource $out */
    public static function row($out, array $values): void
    {
        fputcsv($out, array_map(self::cell(...), $values), ',', '"', '');
    }
}
