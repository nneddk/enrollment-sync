<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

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
     * @param array<string, string> $values the values to change in a valid record
     */
    private static function record(array $values = []): CsvRecord
    {
        $values = [...self::VALID, ...$values];

        return new CsvRecord(7, $values, array_values($values), null);
    }

    /**
     * @return list<string> the row's reason codes, in order
     */
    private static function reasons(ValidatedRow $row): array
    {
        return array_map(static fn (Problem $problem): string => $problem->reason->value, $row->problems);
    }
}
