<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * One data record from a CSV file, before any normalising or validation.
 */
final readonly class CsvRecord
{
    /**
     * @param int $line the data record number: 1-based, header excluded (D16)
     * @param array<string, string> $values the required columns' values, keyed by lower-case column name
     * @param list<string> $raw every field in file order, extra columns included (for rejects.csv)
     */
    public function __construct(
        public int $line,
        public array $values,
        public array $raw,
    ) {
    }
}
