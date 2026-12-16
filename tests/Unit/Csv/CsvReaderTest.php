<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Csv;

use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const ROW = 'jane@example.com,Jane,Doe,CS101,student,'
        . '2026-03-02T09:00:00,2026-11-02T17:00:00,active,2026-02-02T08:00:00';

    /** @var list<string> temporary files, deleted after each test */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            unlink($file);
        }
    }

    public function testReadsTheSampleFile(): void
    {
        $reader = CsvReader::open(dirname(__DIR__, 3) . '/sample/enrolments_sample.csv');
        $records = iterator_to_array($reader->records(), false);

        self::assertSame(range(1, 36), self::lines($records));
        self::assertSame([...CsvReader::REQUIRED_COLUMNS, 'notes'], $reader->columns);
        self::assertSame([
            'email' => 'user1@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $records[0]->values);
        // The file has CRLF line endings: the \r must not end up in the last field.
        self::assertSame('', $records[0]->raw[9]);
        // Data row 10 has an empty last_name.
        self::assertSame('', $records[9]->values['last_name']);
        self::assertSame([], array_filter($records, static fn (CsvRecord $record): bool => $record->problem !== null));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lineEndings(): array
    {
        return ['LF' => ["\n"], 'CRLF' => ["\r\n"]];
    }

    #[DataProvider('lineEndings')]
    public function testReadsEitherLineEnding(string $eol): void
    {
        $records = $this->readCsv(self::HEADER . $eol . self::ROW . $eol . self::ROW . $eol);

        self::assertSame([1, 2], self::lines($records));
        self::assertSame('2026-02-02T08:00:00', $records[1]->values['source_updated_at']);
    }

    public function testMatchesColumnsByNameInAnyOrderAndCase(): void
    {
        $records = $this->readCsv(
            "Source_Updated_At,notes, EMAIL ,status,ends_at,starts_at,role,course_code,last_name,first_name\n"
            . '2026-02-02T08:00:00,VIP,jane@example.com,active,2026-11-02T17:00:00,'
            . "2026-03-02T09:00:00,student,CS101,Doe,Jane\n",
        );

        self::assertSame([
            'email' => 'jane@example.com',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-02T09:00:00',
            'ends_at' => '2026-11-02T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-02T08:00:00',
        ], $records[0]->values);
        self::assertSame('VIP', $records[0]->raw[1]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function delimiters(): array
    {
        return ['comma' => [','], 'semicolon' => [';'], 'tab' => ["\t"]];
    }

    #[DataProvider('delimiters')]
    public function testDetectsTheDelimiterFromTheHeader(string $delimiter): void
    {
        $records = $this->readCsv(
            str_replace(',', $delimiter, self::HEADER) . "\n" . str_replace(',', $delimiter, self::ROW) . "\n",
        );

        self::assertSame('jane@example.com', $records[0]->values['email']);
        self::assertSame('2026-02-02T08:00:00', $records[0]->values['source_updated_at']);
    }

    public function testACommaIsOrdinaryTextInASemicolonFile(): void
    {
        $row = str_replace([',', 'Doe'], [';', 'Doe, Jr'], self::ROW);
        $records = $this->readCsv(str_replace(',', ';', self::HEADER) . "\n" . $row . "\n");

        self::assertSame('Doe, Jr', $records[0]->values['last_name']);
        self::assertSame('CS101', $records[0]->values['course_code']);
    }

    public function testIgnoresAByteOrderMark(): void
    {
        $reader = CsvReader::open($this->csvFile("\xEF\xBB\xBF" . self::HEADER . "\n" . self::ROW . "\n"));
        $records = iterator_to_array($reader->records(), false);

        self::assertSame('email', $reader->columns[0]);
        self::assertSame('jane@example.com', $records[0]->values['email']);
    }

    public function testRejectsAFileWithoutARequiredColumn(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessageIsOrContains('Missing required column(s): role, status');

        CsvReader::open($this->csvFile(
            "email,first_name,last_name,course_code,starts_at,ends_at,source_updated_at\n",
        ));
    }

    public function testRejectsARequiredColumnNamedTwice(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessageIsOrContains('Column(s) named more than once: email');

        CsvReader::open($this->csvFile(self::HEADER . ",Email\n"));
    }

    public function testAllowsAnExtraColumnNamedTwice(): void
    {
        $records = $this->readCsv(self::HEADER . ",notes,notes\n" . self::ROW . ",a,b\n");

        self::assertSame('jane@example.com', $records[0]->values['email']);
    }

    public function testRejectsAFileWithNoHeader(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessageIsOrContains('The file has no header row');

        CsvReader::open($this->csvFile(''));
    }

    public function testRejectsAMissingFile(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessageIsOrContains('File not found: /no/such/enrolments.csv');

        CsvReader::open('/no/such/enrolments.csv');
    }

    public function testRejectsADirectory(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessageIsOrContains("File can't be read");

        CsvReader::open(sys_get_temp_dir());
    }

    public function testRejectsAFileWithoutReadPermission(): void
    {
        // Root can read any file, so this needs a non-root user. The cache moves to /tmp
        // because www-data can't write to .phpunit.cache:
        // docker compose run --rm --user www-data api vendor/bin/phpunit --cache-directory /tmp/phpunit
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Running as root, which can read any file.');
        }
        $path = $this->csvFile(self::HEADER . "\n" . self::ROW . "\n");
        chmod($path, 0o000);

        $this->expectException(CsvException::class);
        $this->expectExceptionMessageIsOrContains("File can't be read: {$path}");

        CsvReader::open($path);
    }

    public function testAMultiLineQuotedFieldIsOneRecord(): void
    {
        $multiLine = str_replace(',Jane,', ",\"Mary\nAnn\",", self::ROW);
        $records = $this->readCsv(self::HEADER . "\n" . $multiLine . "\n" . self::ROW . "\n");

        self::assertSame([1, 2], self::lines($records));
        self::assertSame("Mary\nAnn", $records[0]->values['first_name']);
    }

    #[DataProvider('lineEndings')]
    public function testSkipsBlankLinesButCountsThem(string $eol): void
    {
        $records = $this->readCsv(self::HEADER . $eol . self::ROW . $eol . $eol . $eol . self::ROW . $eol . $eol);

        self::assertSame([1, 4], self::lines($records));
    }

    public function testRowsOfEmptyFieldsCountAsBlankLines(): void
    {
        $records = $this->readCsv(
            self::HEADER . "\n" . ",,,,,,,,\n" . " , ,\n" . "   \n" . self::ROW . "\n",
        );

        self::assertSame([4], self::lines($records));
    }

    public function testFlagsARecordWithTooFewFields(): void
    {
        $short = substr(self::ROW, 0, (int) strrpos(self::ROW, ','));
        $records = $this->readCsv(self::HEADER . "\n" . $short . "\n");

        self::assertSame('Expected 9 fields, found 8', $records[0]->problem);
        self::assertSame('active', $records[0]->values['status']);
        self::assertSame('', $records[0]->values['source_updated_at']);
    }

    public function testAcceptsARecordThatStopsBeforeTrailingExtraColumns(): void
    {
        $records = $this->readCsv(self::HEADER . ",notes,source\n" . self::ROW . "\n" . self::ROW . ",a note\n");

        self::assertNull($records[0]->problem);
        self::assertNull($records[1]->problem);
        self::assertSame('2026-02-02T08:00:00', $records[0]->values['source_updated_at']);
    }

    public function testFlagsARecordThatStopsBeforeARequiredColumn(): void
    {
        $short = substr(self::ROW, 0, (int) strrpos(self::ROW, ','));
        $records = $this->readCsv(self::HEADER . ",notes\n" . $short . "\n");

        self::assertSame('Expected 10 fields, found 8', $records[0]->problem);
    }

    public function testFlagsARecordWithTooManyFields(): void
    {
        $records = $this->readCsv(self::HEADER . "\n" . self::ROW . ",extra\n" . self::ROW . "\n");

        self::assertSame('Expected 9 fields, found 10', $records[0]->problem);
        self::assertSame('2026-02-02T08:00:00', $records[0]->values['source_updated_at']);
        self::assertSame(['extra'], array_slice($records[0]->raw, 9));
        self::assertNull($records[1]->problem);
    }

    public function testConvertsWindows1252RecordsToUtf8(): void
    {
        // In Windows-1252, \xE9 is é and \x92 is a right single quote (’).
        $windows1252 = str_replace(',Jane,Doe,', ",Ren\xE9e,O\x92Brien,", self::ROW);
        // Already UTF-8: ā isn't in Windows-1252, so converting this would garble it.
        $utf8 = str_replace(',Jane,Doe,', ',Tāne,Rēweti,', self::ROW);
        $records = $this->readCsv(self::HEADER . "\n" . $windows1252 . "\n" . $utf8 . "\n");

        self::assertSame('Renée', $records[0]->values['first_name']);
        self::assertSame('O’Brien', $records[0]->values['last_name']);
        self::assertSame('Renée', $records[0]->raw[1]);
        self::assertSame('Tāne', $records[1]->values['first_name']);
        self::assertSame('Rēweti', $records[1]->values['last_name']);
    }

    public function testAQuoteInsideAQuotedFieldIsWrittenTwice(): void
    {
        $row = str_replace(',Doe,', ',"O""Brien",', self::ROW);
        $records = $this->readCsv(self::HEADER . "\n" . $row . "\n");

        self::assertSame('O"Brien', $records[0]->values['last_name']);
    }

    public function testABackslashIsAnOrdinaryCharacter(): void
    {
        // With PHP's old default escape character, \" would not end the quoted field.
        $row = str_replace(',Doe,', ',"Doe\\",', self::ROW);
        $records = $this->readCsv(self::HEADER . "\n" . $row . "\n");

        self::assertSame('Doe\\', $records[0]->values['last_name']);
        self::assertSame('CS101', $records[0]->values['course_code']);
    }

    public function testRecordsCanBeReadMoreThanOnce(): void
    {
        $reader = CsvReader::open($this->csvFile(self::HEADER . "\n" . self::ROW . "\n"));

        $firstPass = iterator_to_array($reader->records(), false);
        $secondPass = iterator_to_array($reader->records(), false);

        self::assertCount(1, $secondPass);
        self::assertEquals($firstPass, $secondPass);
    }

    private function csvFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }

    /**
     * @return list<CsvRecord>
     */
    private function readCsv(string $contents): array
    {
        return iterator_to_array(CsvReader::open($this->csvFile($contents))->records(), false);
    }

    /**
     * @param list<CsvRecord> $records
     * @return list<int>
     */
    private static function lines(array $records): array
    {
        return array_map(static fn (CsvRecord $record): int => $record->line, $records);
    }
}
