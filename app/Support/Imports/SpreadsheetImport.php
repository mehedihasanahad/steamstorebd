<?php

namespace App\Support\Imports;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The shape of a catalog import: read the sheet, check each row on its own,
 * write the ones that pass and report the ones that do not.
 *
 * Rows are independent. There is no transaction around the file, because the
 * whole point of the per-row report is that an admin can fix twelve rows and
 * re-upload only those -- rolling 500 good rows back because of them would
 * make that impossible.
 *
 * Nothing imported is ever switched on. Every record here arrives without the
 * image it is meant to be shown with, so it is created inactive and an admin
 * publishes it after uploading artwork.
 */
abstract class SpreadsheetImport
{
    /** What the admin is importing, for the notification: "brands". */
    abstract public static function label(): string;

    /**
     * The sheet's columns, in order: column name => the example in the
     * template. A `*` on the end of a description marks a required column.
     *
     * @return array<string, string>
     */
    abstract public static function template(): array;

    /**
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    abstract protected function rules(array $row): array;

    /**
     * Write one checked row.
     *
     * @param  array<string, string>  $row
     * @return string|null  why the row was left out, or null when it was written
     */
    abstract protected function store(array $row): ?string;

    public function import(string $path): ImportResult
    {
        $result = new ImportResult();

        foreach (Spreadsheet::rows($path) as $number => $row) {
            $row = $this->prepare($row);

            $validator = Validator::make($row, $this->rules($row), $this->messages());

            if ($validator->fails()) {
                $result->recordSkipped($number, implode(' ', $validator->errors()->all()));

                continue;
            }

            if ($reason = $this->store($row)) {
                $result->recordSkipped($number, $reason);

                continue;
            }

            $result->recordCreated();
        }

        return $result;
    }

    /**
     * Fill in what the sheet is allowed to leave out, before anything is
     * checked -- a slug validated for uniqueness has to be the slug that
     * would actually be written.
     *
     * @param  array<string, string>  $row
     * @return array<string, string>
     */
    protected function prepare(array $row): array
    {
        if (($row['slug'] ?? '') === '' && ($row['name'] ?? '') !== '') {
            $row['slug'] = Str::slug($row['name']);
        }

        return $row;
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'slug.unique' => 'The slug :input is already taken.',
        ];
    }

    /** The header row of the sample file. @return array<int, string> */
    public static function headers(): array
    {
        return array_keys(static::template());
    }

    /** The one filled-in example row of the sample file. @return array<int, string> */
    public static function example(): array
    {
        return array_values(static::template());
    }

    /**
     * A cell, or null when the sheet left it blank -- so a nullable column
     * stays null rather than becoming an empty string.
     *
     * @param  array<string, string>  $row
     */
    protected function value(array $row, string $column): ?string
    {
        $value = trim($row[$column] ?? '');

        return $value === '' ? null : $value;
    }

    /** @param array<string, string> $row */
    protected function integer(array $row, string $column, int $default = 0): int
    {
        $value = $this->value($row, $column);

        return $value === null ? $default : (int) $value;
    }

    /** @param array<string, string> $row */
    protected function decimal(array $row, string $column): ?float
    {
        $value = $this->value($row, $column);

        return $value === null ? null : (float) $value;
    }

    /**
     * Spreadsheets spell "true" a dozen ways. yes / y / true / 1 are on,
     * no / n / false / 0 are off, and anything else falls back to the default.
     *
     * @param  array<string, string>  $row
     */
    protected function boolean(array $row, string $column, bool $default = false): bool
    {
        $value = strtolower((string) $this->value($row, $column));

        return match ($value) {
            'yes', 'y', 'true', '1'  => true,
            'no', 'n', 'false', '0'  => false,
            default                  => $default,
        };
    }
}
