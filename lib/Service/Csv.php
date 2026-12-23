<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

/** CSV for spreadsheets: UTF-8 with a byte-order mark, and no cell that a spreadsheet would run as a formula. */
final class Csv
{
    public static function build(array $header, array $rows): string
    {
        $out = "\xEF\xBB\xBF" . self::line($header);
        foreach ($rows as $r) {
            $out .= self::line($r);
        }
        return $out;
    }

    private static function line(array $cells): string
    {
        return implode(',', array_map([self::class, 'cell'], $cells)) . "\r\n";
    }

    public static function cell(mixed $v): string
    {
        $s = $v === null ? '' : (is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v);
        // A leading = + - @ (or tab/CR) makes Excel and LibreOffice evaluate the cell.
        if ($s !== '' && !is_int($v) && !is_float($v) && strpbrk($s[0], "=+-@\t\r") !== false) {
            $s = "'" . $s;
        }
        return '"' . str_replace('"', '""', $s) . '"';
    }
}
