<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Import\Problem;
use EnrolmentSync\Import\ValidatedRow;
use EnrolmentSync\Import\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    /** A valid record's values, which each test changes where it needs to. */
    private const VALID = [
        'email' => 'jane@example.com',
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-02T09:00:00',
        'ends_at' => '2026-11-02T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-02T08:00:00',
    ];

    public function testNormalisesAValidRecord(): void
    {
        $row = Validator::validate(self::record([
            'email' => ' JANE@Example.com ',
            'first_name' => 'JANE',
            'last_name' => 'doe',
            'course_code' => ' cs101',
            'role' => 'Teacher ',
            'status' => ' ACTIVE',
        ]));

        self::assertTrue($row->isValid());
        self::assertSame(7, $row->line);
        self::assertSame('jane@example.com', $row->email);
        self::assertSame('Jane', $row->firstName);
        self::assertSame('Doe', $row->lastName);
        self::assertSame('CS101', $row->courseCode);
        self::assertSame('teacher', $row->role);
        self::assertSame('active', $row->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEmails(): array
    {
        return [
            // The sample file's data row 5.
            'two @ signs' => ['john@example.com@example.com'],
            'no @ sign' => ['jane.example.com'],
            'no top-level domain' => ['jane@example'],
            'space inside' => ['jane doe@example.com'],
        ];
    }

    #[DataProvider('invalidEmails')]
    public function testReportsAnInvalidEmail(string $email): void
    {
        $row = Validator::validate(self::record(['email' => $email]));

        self::assertSame(['invalid_email'], self::reasons($row));
        self::assertSame("email \"{$email}\" is not a valid address", $row->problems[0]->message);
    }

    public function testAcceptsLettersOutsideAsciiBeforeTheAtSign(): void
    {
        self::assertTrue(Validator::validate(self::record(['email' => "\u{00E5}sa@example.com"]))->isValid());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function columns(): array
    {
        return array_combine(
            CsvReader::REQUIRED_COLUMNS,
            array_map(static fn (string $column): array => [$column], CsvReader::REQUIRED_COLUMNS),
        );
    }

    #[DataProvider('columns')]
    public function testReportsAnEmptyField(string $column): void
    {
        $row = Validator::validate(self::record([$column => '']));

        // An empty email is missing_field, not invalid_email (D7).
        self::assertSame(['missing_field'], self::reasons($row));
        self::assertSame("{$column} is empty", $row->problems[0]->message);
    }

    public function testCountsOnlySpacesAsEmpty(): void
    {
        $row = Validator::validate(self::record(['course_code' => " \t "]));

        self::assertSame(['course_code is empty'], self::messages($row));
    }

    public function testCountsANameThatIsEmptyAfterNormalisingAsEmpty(): void
    {
        $row = Validator::validate(self::record(['first_name' => "\x01\x02"]));

        self::assertSame(['first_name is empty'], self::messages($row));
    }

    public function testReportsAnUnknownRoleAsMissingField(): void
    {
        $row = Validator::validate(self::record(['role' => 'Tutor']));

        self::assertSame(['missing_field'], self::reasons($row));
        self::assertSame(['role "tutor" is not one of student, teacher, assistant'], self::messages($row));
    }

    public function testReportsAnUnknownStatusAsMissingField(): void
    {
        $row = Validator::validate(self::record(['status' => 'completed']));

        self::assertSame(['missing_field'], self::reasons($row));
        self::assertSame(['status "completed" is not one of active, suspended'], self::messages($row));
    }

    public function testReportsAWrongFieldCountAsMissingField(): void
    {
        $row = Validator::validate(self::record(problem: 'Expected 9 fields, found 8'));

        self::assertSame(['missing_field'], self::reasons($row));
        self::assertSame(['Expected 9 fields, found 8'], self::messages($row));
    }

    public function testReportsEveryMissingFieldInColumnOrder(): void
    {
        $row = Validator::validate(self::record(['role' => '', 'last_name' => ''], 'Expected 9 fields, found 7'));

        self::assertSame(
            ['Expected 9 fields, found 7', 'last_name is empty', 'role is empty'],
            self::messages($row),
        );
    }

    /**
     * @param array<string, string> $values the values to change in a valid record
     */
    private static function record(array $values = [], ?string $problem = null): CsvRecord
    {
        $values = [...self::VALID, ...$values];

        return new CsvRecord(7, $values, array_values($values), $problem);
    }

    /**
     * @return list<string> the row's reason codes, in order
     */
    private static function reasons(ValidatedRow $row): array
    {
        return array_map(static fn (Problem $problem): string => $problem->reason->value, $row->problems);
    }

    /**
     * @return list<string> the row's problem messages, in order
     */
    private static function messages(ValidatedRow $row): array
    {
        return array_map(static fn (Problem $problem): string => $problem->message, $row->problems);
    }
}
