<?php

namespace App\Support\Imports;

/**
 * What one spreadsheet import did: the rows it wrote, and the rows it refused
 * together with the reason.
 *
 * A refused row is not a failed import. Every other row is still created, so
 * the admin fixes what the report names -- a missing brand, a duplicate slug
 * -- and re-uploads a sheet holding only those rows.
 */
final class ImportResult
{
    public int $created = 0;

    /** @var array<int, string> row number in the file => why it was left out */
    public array $skipped = [];

    public function recordCreated(): void
    {
        $this->created++;
    }

    public function recordSkipped(int $row, string $reason): void
    {
        $this->skipped[$row] = $reason;
    }

    public function skippedCount(): int
    {
        return count($this->skipped);
    }

    public function isEmpty(): bool
    {
        return $this->created === 0 && $this->skipped === [];
    }

    /**
     * The refusals as "Row 4: ..." lines.
     *
     * @return array<int, string>
     */
    public function skippedLines(?int $limit = null): array
    {
        $lines = [];

        foreach ($this->skipped as $row => $reason) {
            $lines[] = "Row {$row}: {$reason}";
        }

        return $limit === null ? $lines : array_slice($lines, 0, $limit);
    }
}
