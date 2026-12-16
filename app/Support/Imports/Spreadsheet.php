<?php

namespace App\Support\Imports;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ODS\Options as OdsOptions;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;

/**
 * Reading an uploaded workbook, and writing the blank one an admin starts from.
 *
 * Only the first sheet is read: later sheets are where people keep notes and
 * working columns, and importing those would create nonsense rows.
 *
 * Empty rows are preserved on purpose. The row numbers in the result are what
 * the admin sees down the side of their own spreadsheet, so "Row 14" points at
 * row 14 even when row 9 was left blank.
 */
final class Spreadsheet
{
    /** @var array<int, string> */
    public const EXTENSIONS = ['xlsx', 'csv', 'ods'];

    /**
     * Every data row of the first sheet, keyed by its row number in the file,
     * each row keyed by the header above it.
     *
     * @return array<int, array<string, string>>
     */
    public static function rows(string $path): array
    {
        $reader = self::readerFor($path);
        $reader->open($path);

        $headers = null;
        $rows    = [];
        $number  = 0;

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $number++;
                $values = array_map(self::text(...), $row->toArray());

                if ($headers === null) {
                    $headers = array_map(self::headerKey(...), $values);

                    continue;
                }

                // A blank line in the middle of a sheet is spacing, not a row.
                if (implode('', $values) === '') {
                    continue;
                }

                $rows[$number] = self::combine($headers, $values);
            }

            break;
        }

        $reader->close();

        return $rows;
    }

    /**
     * Write a workbook of one header row plus `$rows`, and return the path.
     *
     * @param  array<int, string>              $headers
     * @param  array<int, array<int, string>>  $rows
     */
    public static function write(string $path, array $headers, array $rows = []): string
    {
        $writer = new XlsxWriter();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($headers));

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }

        $writer->close();

        return $path;
    }

    private static function readerFor(string $path): ReaderInterface
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'xlsx' => new XlsxReader(tap(new XlsxOptions(), fn (XlsxOptions $o) => $o->SHOULD_PRESERVE_EMPTY_ROWS = true)),
            'csv'  => new CsvReader(tap(new CsvOptions(), fn (CsvOptions $o) => $o->SHOULD_PRESERVE_EMPTY_ROWS = true)),
            'ods'  => new OdsReader(tap(new OdsOptions(), fn (OdsOptions $o) => $o->SHOULD_PRESERVE_EMPTY_ROWS = true)),
            default => throw new RuntimeException('Unsupported spreadsheet format: ' . pathinfo($path, PATHINFO_BASENAME)),
        };
    }

    /**
     * A cell as the importer sees it: always a trimmed string.
     *
     * Excel hands back floats, booleans and DateTimes for cells that look like
     * numbers and dates, and a validator written against strings would reject
     * half of them.
     */
    private static function text(mixed $value): string
    {
        return match (true) {
            $value === null                  => '',
            is_bool($value)                  => $value ? '1' : '0',
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            default                          => trim((string) $value),
        };
    }

    /** Headers are matched case- and spacing-insensitively: "Sort Order" is sort_order. */
    private static function headerKey(string $header): string
    {
        return str_replace([' ', '-'], '_', strtolower(trim($header)));
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, string>  $values
     * @return array<string, string>
     */
    private static function combine(array $headers, array $values): array
    {
        $row = [];

        foreach ($headers as $index => $header) {
            if ($header === '') {
                continue;
            }

            $row[$header] = $values[$index] ?? '';
        }

        return $row;
    }
}
