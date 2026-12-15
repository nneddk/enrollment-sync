<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use Generator;

/**
 * Streams an enrolment CSV file one record at a time, so memory use doesn't grow with the file.
 *
 * open() checks the file and its header straight away. records() then reads the data,
 * and re-reads the file each time it is called, once per pass.
 */
final readonly class CsvReader
{
    /** The brief's columns. Every one must be in the header (D14, D15). */
    public const REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    /** The UTF-8 byte-order mark, which some editors write at the very start of a file. */
    private const BOM = "\xEF\xBB\xBF";

    /** The delimiters different exporting systems use, comma first (D15). */
    private const DELIMITERS = [',', ';', "\t"];

    private const ENCLOSURE = '"';

    /**
     * An empty escape character gives standard CSV quoting: a quote inside a quoted field
     * is written twice (""), and a backslash is an ordinary character. PHP 8.4 deprecates
     * leaving the argument out, because its default ("\\") is going to change.
     */
    private const ESCAPE = '';

    /**
     * @param list<string> $columns the header's column names, as written in the file
     * @param array<string, int> $positions each required column's position in a record
     */
    private function __construct(
        private string $path,
        private string $delimiter,
        public array $columns,
        private array $positions,
    ) {
    }

    /**
     * Opens a CSV file and checks its header.
     *
     * @throws CsvException if the file can't be read, has no header, or its header is missing
     *                      a required column or names one twice (D15, D24)
     */
    public static function open(string $path): self
    {
        $handle = self::openFile($path);
        $line = fgets($handle);
        fclose($handle);

        // fgets() returns false for an empty file. Neither the byte-order mark nor the
        // line ending is part of the header (D15).
        $line = $line === false ? '' : $line;
        if (str_starts_with($line, self::BOM)) {
            $line = substr($line, strlen(self::BOM));
        }
        $line = rtrim($line, "\r\n");
        if (trim($line) === '') {
            throw new CsvException("The file has no header row: {$path}");
        }

        $delimiter = self::detectDelimiter($line);
        $columns = self::toUtf8(str_getcsv($line, $delimiter, self::ENCLOSURE, self::ESCAPE));

        return new self($path, $delimiter, $columns, self::locateRequiredColumns($columns));
    }

    /**
     * Yields every data record in the file, in order. Each call reads the file again.
     *
     * @return Generator<int, CsvRecord>
     * @throws CsvException if the file can no longer be read
     */
    public function records(): Generator
    {
        $handle = self::openFile($this->path);
        try {
            fgets($handle); // the header, already checked by open()
            $line = 0;
            // fgetcsv() reads a whole record, so a quoted field spanning several lines is one record.
            while (($fields = fgetcsv($handle, null, $this->delimiter, self::ENCLOSURE, self::ESCAPE)) !== false) {
                $line++;
                // A blank line is skipped, but still counted, so line N stays
                // spreadsheet row N + 1 (D16).
                if (self::isBlank($fields)) {
                    continue;
                }
                yield $this->toRecord($line, self::toUtf8($fields));
            }
        } finally {
            // Runs even if the caller stops iterating early.
            fclose($handle);
        }
    }

    /**
     * @return resource
     * @throws CsvException
     */
    private static function openFile(string $path)
    {
        if (!file_exists($path)) {
            throw new CsvException("File not found: {$path}");
        }
        $handle = is_file($path) && is_readable($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new CsvException("File can't be read: {$path}");
        }

        return $handle;
    }

    /**
     * Picks the delimiter that appears most often in the header line (D15). Column names
     * don't contain delimiters, so the count is reliable. On a tie the earlier one in
     * DELIMITERS wins, so a header with none of them is read as comma-separated.
     */
    private static function detectDelimiter(string $headerLine): string
    {
        $best = self::DELIMITERS[0];
        foreach (self::DELIMITERS as $delimiter) {
            if (substr_count($headerLine, $delimiter) > substr_count($headerLine, $best)) {
                $best = $delimiter;
            }
        }

        return $best;
    }

    /**
     * Finds each required column by name: case-insensitive, in any order (D15).
     * Extra columns, such as notes, are ignored (D14).
     *
     * @param list<string> $columns
     * @return array<string, int>
     * @throws CsvException if a required column is missing, or named more than once (D24)
     */
    private static function locateRequiredColumns(array $columns): array
    {
        $names = array_map(static fn (string $name): string => strtolower(trim($name)), $columns);

        $positions = [];
        $missing = [];
        $repeated = [];
        foreach (self::REQUIRED_COLUMNS as $required) {
            $found = array_keys($names, $required, true);
            if ($found === []) {
                $missing[] = $required;
            } elseif (count($found) > 1) {
                $repeated[] = $required;
            } else {
                $positions[$required] = $found[0];
            }
        }

        if ($missing !== []) {
            throw new CsvException('Missing required column(s): ' . implode(', ', $missing));
        }
        if ($repeated !== []) {
            throw new CsvException('Column(s) named more than once: ' . implode(', ', $repeated));
        }

        return $positions;
    }

    /**
     * A blank line, for which fgetcsv() returns [null], or a row whose fields are all empty
     * or spaces, such as the ",,,,,,,,," rows spreadsheet exports add (D25).
     *
     * @param array<int, string|null> $fields
     */
    private static function isBlank(array $fields): bool
    {
        return array_all($fields, static fn (?string $field): bool => trim($field ?? '') === '');
    }

    /**
     * Exports from Windows systems are often Windows-1252, not UTF-8. A record that isn't
     * valid UTF-8 is converted from Windows-1252; valid UTF-8 is left as it is (D15).
     * The check is per record, so a file that mixes the two is still read correctly.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    private static function toUtf8(array $fields): array
    {
        if (mb_check_encoding($fields, 'UTF-8')) {
            return $fields;
        }

        return mb_convert_encoding($fields, 'UTF-8', 'Windows-1252');
    }

    /**
     * @param list<string> $fields
     */
    private function toRecord(int $line, array $fields): CsvRecord
    {
        $values = [];
        foreach ($this->positions as $column => $position) {
            $values[$column] = $fields[$position] ?? '';
        }

        // A record may stop before trailing columns that aren't required, such as an empty notes
        // column that some exports leave out. One that stops before a required column, or has
        // more fields than the header, is flagged; the validator reports it as missing_field (D16).
        $problem = null;
        if (count($fields) > count($this->columns) || count($fields) <= max($this->positions)) {
            $problem = sprintf('Expected %d fields, found %d', count($this->columns), count($fields));
        }

        return new CsvRecord($line, $values, $fields, $problem);
    }
}
