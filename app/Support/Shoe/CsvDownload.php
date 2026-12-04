<?php

namespace App\Support\Shoe;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** New Valance (shoe_quick) — a UTF-8 CSV download (BOM first so Excel reads the Bengali headings), cells guarded against spreadsheet formula injection. */
final class CsvDownload
{
    /** @param array<int,array<int,mixed>> $rows */
    public static function make(string $filename, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($out, array_map([self::class, 'cell'], $row));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** a text cell that starts like a formula is prefixed so a spreadsheet shows it instead of running it; numbers stay numbers */
    public static function cell(mixed $v): string
    {
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        $s = (string) $v;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($s)) {
            return "'".$s;
        }

        return $s;
    }
}
