<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use DateTimeImmutable;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Import\InFileClassifier;
use EnrolmentSync\Import\InFileOutcome;
use EnrolmentSync\Import\Problem;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\ValidatedRow;
use EnrolmentSync\Import\Validator;
use PHPUnit\Framework\TestCase;

final class InFileClassifierTest extends TestCase
{
    public function testClassifiesTheSampleFile(): void
    {
        $reader = CsvReader::open(dirname(__DIR__, 3) . '/sample/enrolments_sample.csv');
        $rows = (static function () use ($reader): iterable {
            foreach ($reader->records() as $record) {
                yield Validator::validate($record);
            }
        })();

        $classifier = InFileClassifier::scan($rows);

        // Every email but user15's is on one row, so each row that passes gives its user's name.
        $expected = array_fill(1, 36, InFileOutcome::WinsName);
        $expected[5] = InFileOutcome::Invalid; // two @ signs
        $expected[10] = InFileOutcome::Invalid; // empty last_name
        $expected[15] = InFileOutcome::RoleConflict; // user15@example.com, ENG120, assistant
        $expected[16] = InFileOutcome::RoleConflict; // USER15@EXAMPLE.COM, ENG120, teacher
        self::assertSame(array_values($expected), self::outcomes($classifier, 36));
    }

    public function testPassesRowsWithDifferentKeys(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student'),
            self::row(2, 'ana@example.com', 'BIO150', 'student'),
            self::row(3, 'ben@example.com', 'CS101', 'student'),
        ]);

        // Rows 1 and 2 have the same timestamp, so the first of them gives Ana's name (D10).
        self::assertSame(
            [InFileOutcome::WinsName, InFileOutcome::Passed, InFileOutcome::WinsName],
            self::outcomes($classifier, 3),
        );
    }

    public function testSkipsARepeatedKeyAsStaleIfOlderAndAsDuplicateOtherwise(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student', '2026-02-10T08:00:00Z'),
            self::row(2, 'ana@example.com', 'CS101', 'student', '2026-02-09T08:00:00Z'),
            // An equal timestamp is a duplicate (D6).
            self::row(3, 'ana@example.com', 'CS101', 'student', '2026-02-10T08:00:00Z'),
            // So is a newer one: the first occurrence wins (D3).
            self::row(4, 'ana@example.com', 'CS101', 'student', '2026-02-11T08:00:00Z'),
            self::row(5, 'ana@example.com', 'CS101', 'student', '2026-02-10T07:59:59.999999Z'),
        ]);

        self::assertSame([
            InFileOutcome::WinsName,
            InFileOutcome::StaleSource,
            InFileOutcome::DuplicateInFile,
            InFileOutcome::DuplicateInFile,
            InFileOutcome::StaleSource,
        ], self::outcomes($classifier, 5));
    }

    public function testComparesARepeatedKeyWithItsFirstOccurrence(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student', '2026-02-10T08:00:00Z'),
            self::row(2, 'ana@example.com', 'CS101', 'student', '2026-02-12T08:00:00Z'),
            // Older than row 2, but newer than the first occurrence.
            self::row(3, 'ana@example.com', 'CS101', 'student', '2026-02-11T08:00:00Z'),
        ]);

        self::assertSame(InFileOutcome::DuplicateInFile, $classifier->outcome(3));
    }

    public function testMatchesKeysAfterNormalising(): void
    {
        $classifier = InFileClassifier::scan([
            Validator::validate(self::record(1, 'user15@example.com', 'eng120', 'student')),
            Validator::validate(self::record(2, ' USER15@EXAMPLE.COM', 'ENG120 ', 'Student')),
        ]);

        self::assertSame(InFileOutcome::DuplicateInFile, $classifier->outcome(2));
    }

    public function testMarksBothRolesOfARoleConflictAsConflicts(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'ENG120', 'assistant'),
            self::row(2, 'ben@example.com', 'ENG120', 'student'),
            self::row(3, 'ana@example.com', 'ENG120', 'teacher'),
        ]);

        self::assertSame(
            [InFileOutcome::RoleConflict, InFileOutcome::WinsName, InFileOutcome::RoleConflict],
            self::outcomes($classifier, 3),
        );
    }

    public function testMarksEveryRoleOfARoleConflictAsConflicts(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'ENG120', 'assistant'),
            self::row(2, 'ana@example.com', 'ENG120', 'teacher'),
            self::row(3, 'ana@example.com', 'ENG120', 'student'),
        ]);

        self::assertSame(array_fill(0, 3, InFileOutcome::RoleConflict), self::outcomes($classifier, 3));
    }

    public function testSkipsARepeatedRoleInsideARoleConflict(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'ENG120', 'assistant', '2026-02-10T08:00:00Z'),
            self::row(2, 'ana@example.com', 'ENG120', 'teacher', '2026-02-10T08:00:00Z'),
            // Same key as row 1: the key check comes before the role conflict (D4).
            self::row(3, 'ana@example.com', 'ENG120', 'assistant', '2026-02-11T08:00:00Z'),
            self::row(4, 'ana@example.com', 'ENG120', 'teacher', '2026-02-09T08:00:00Z'),
        ]);

        self::assertSame([
            InFileOutcome::RoleConflict,
            InFileOutcome::RoleConflict,
            InFileOutcome::DuplicateInFile,
            InFileOutcome::StaleSource,
        ], self::outcomes($classifier, 4));
    }

    public function testLeavesInvalidRowsOutOfTheChecks(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student', problems: [
                new Problem(Reason::BadDate, 'starts_at "2026-02-30" is not a valid Pacific/Auckland date and time'),
            ]),
            // Would be a duplicate of row 1 if row 1 were valid.
            self::row(2, 'ana@example.com', 'CS101', 'student'),
        ]);

        self::assertSame([InFileOutcome::Invalid, InFileOutcome::WinsName], self::outcomes($classifier, 2));
    }

    public function testDoesNotLetAnInvalidRowCauseARoleConflict(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student'),
            self::row(2, 'ana@example.com', 'CS101', 'teacher', problems: [
                new Problem(Reason::MissingField, 'last_name is empty'),
            ]),
        ]);

        self::assertSame([InFileOutcome::WinsName, InFileOutcome::Invalid], self::outcomes($classifier, 2));
    }

    public function testTakesTheNameFromTheNewestPassedRowOfEachEmail(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student', '2026-02-10T08:00:00Z'),
            self::row(2, 'ben@example.com', 'CS101', 'student', '2026-02-12T08:00:00Z'),
            self::row(3, 'ana@example.com', 'BIO150', 'student', '2026-02-11T08:00:00Z'),
            self::row(4, 'ana@example.com', 'PHY210', 'student', '2026-02-09T08:00:00Z'),
            self::row(5, 'ben@example.com', 'BIO150', 'student', '2026-02-11T08:00:00Z'),
        ]);

        self::assertSame([
            InFileOutcome::Passed,
            InFileOutcome::WinsName,
            InFileOutcome::WinsName,
            InFileOutcome::Passed,
            InFileOutcome::Passed,
        ], self::outcomes($classifier, 5));
    }

    public function testTakesTheNameFromTheFirstOfTheNewestRowsOnATie(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'PHY210', 'student', '2026-02-09T08:00:00Z'),
            self::row(2, 'ana@example.com', 'CS101', 'student', '2026-02-11T08:00:00Z'),
            self::row(3, 'ana@example.com', 'BIO150', 'student', '2026-02-11T08:00:00Z'),
        ]);

        // Row 3's key sorts before row 2's, but row 2 comes first in the file.
        self::assertSame(
            [InFileOutcome::Passed, InFileOutcome::WinsName, InFileOutcome::Passed],
            self::outcomes($classifier, 3),
        );
    }

    public function testNeverTakesTheNameFromASkippedOrConflictingRow(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student', '2026-02-10T08:00:00Z'),
            // A newer duplicate (D3), and a newer role conflict: neither is applied.
            self::row(2, 'ana@example.com', 'CS101', 'student', '2026-02-20T08:00:00Z'),
            self::row(3, 'ana@example.com', 'ENG120', 'student', '2026-02-21T08:00:00Z'),
            self::row(4, 'ana@example.com', 'ENG120', 'teacher', '2026-02-22T08:00:00Z'),
        ]);

        self::assertSame([
            InFileOutcome::WinsName,
            InFileOutcome::DuplicateInFile,
            InFileOutcome::RoleConflict,
            InFileOutcome::RoleConflict,
        ], self::outcomes($classifier, 4));
    }

    public function testGivesNoNameWinnerToAnEmailWithOnlyConflicts(): void
    {
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'ENG120', 'assistant'),
            self::row(2, 'ana@example.com', 'ENG120', 'teacher'),
            self::row(3, 'ben@example.com', 'ENG120', 'teacher'),
        ]);

        self::assertSame(
            [InFileOutcome::RoleConflict, InFileOutcome::RoleConflict, InFileOutcome::WinsName],
            self::outcomes($classifier, 3),
        );
    }

    public function testKeepsEmailsThatStartTheSameApart(): void
    {
        // "ana@example.com" is the start of "ana@example.com.au", and "\0" sorts before ".".
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student', '2026-02-10T08:00:00Z'),
            self::row(2, 'ana@example.com.au', 'CS101', 'student', '2026-02-11T08:00:00Z'),
            self::row(3, 'ana@example.com', 'BIO150', 'student', '2026-02-09T08:00:00Z'),
        ]);

        self::assertSame(
            [InFileOutcome::WinsName, InFileOutcome::WinsName, InFileOutcome::Passed],
            self::outcomes($classifier, 3),
        );
    }

    public function testKeepsLineNumbersAcrossLinesWithoutARow(): void
    {
        // Lines 2 and 3 were blank.
        $classifier = InFileClassifier::scan([
            self::row(1, 'ana@example.com', 'CS101', 'student'),
            self::row(4, 'ana@example.com', 'CS101', 'student'),
        ]);

        self::assertSame(InFileOutcome::DuplicateInFile, $classifier->outcome(4));
    }

    /**
     * A row as the validator returns it: valid unless problems are given.
     *
     * @param list<Problem> $problems
     */
    private static function row(
        int $line,
        string $email,
        string $courseCode,
        string $role,
        string $sourceUpdatedAt = '2026-02-10T08:00:00Z',
        array $problems = [],
    ): ValidatedRow {
        return new ValidatedRow(
            line: $line,
            email: $email,
            firstName: 'Ana',
            lastName: 'Lee',
            courseCode: $courseCode,
            role: $role,
            status: 'active',
            startsAt: new DateTimeImmutable('2026-03-01T20:00:00Z'),
            endsAt: new DateTimeImmutable('2026-11-01T04:00:00Z'),
            sourceUpdatedAt: new DateTimeImmutable($sourceUpdatedAt),
            problems: $problems,
        );
    }

    /**
     * A CSV record, for tests that go through the validator.
     */
    private static function record(int $line, string $email, string $courseCode, string $role): CsvRecord
    {
        $values = [
            'email' => $email,
            'first_name' => 'Ana',
            'last_name' => 'Lee',
            'course_code' => $courseCode,
            'role' => $role,
            'starts_at' => '2026-03-02T09:00:00',
            'ends_at' => '2026-11-02T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-10T08:00:00',
        ];

        return new CsvRecord($line, $values, array_values($values), null);
    }

    /**
     * @return list<InFileOutcome> the outcomes of lines 1 to $lines
     */
    private static function outcomes(InFileClassifier $classifier, int $lines): array
    {
        return array_map($classifier->outcome(...), range(1, $lines));
    }
}
