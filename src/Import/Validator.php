<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use EnrolmentSync\Csv\CsvRecord;

/**
 * Normalises a CSV record, then checks it against the brief's rules.
 *
 * Every problem is reported, in the brief's order (D7). Pure functions: no state, no database.
 */
final class Validator
{
    private const ROLES = ['student', 'teacher', 'assistant'];
    private const STATUSES = ['active', 'suspended'];
    private const DATE_COLUMNS = ['starts_at', 'ends_at', 'source_updated_at'];

    public static function validate(CsvRecord $record): ValidatedRow
    {
        // Normalising comes first, so " JANE@EXAMPLE.COM" is checked as "jane@example.com".
        // The fields are in the brief's column order, which is the order problems are listed in.
        $values = $record->values;
        $fields = [
            'email' => Normaliser::email($values['email']),
            'first_name' => Normaliser::name($values['first_name']),
            'last_name' => Normaliser::name($values['last_name']),
            'course_code' => Normaliser::courseCode($values['course_code']),
            'role' => Normaliser::role($values['role']),
            'starts_at' => trim($values['starts_at']),
            'ends_at' => trim($values['ends_at']),
            'status' => Normaliser::status($values['status']),
            'source_updated_at' => trim($values['source_updated_at']),
        ];

        // Local Pacific/Auckland time to UTC; null if empty or not a valid date (D8).
        $dates = [];
        foreach (self::DATE_COLUMNS as $column) {
            $dates[$column] = $fields[$column] === '' ? null : AucklandTime::toUtc($fields[$column]);
        }

        // The ... spread joins the lists, keeping the brief's order (D7).
        $problems = [
            ...self::checkEmail($fields['email']),
            ...self::checkRequiredFields($record, $fields),
            ...self::checkDates($fields, $dates),
            ...self::checkOrder($dates['starts_at'], $dates['ends_at']),
        ];

        return new ValidatedRow(
            line: $record->line,
            email: $fields['email'],
            firstName: $fields['first_name'],
            lastName: $fields['last_name'],
            courseCode: $fields['course_code'],
            role: $fields['role'],
            status: $fields['status'],
            startsAt: $dates['starts_at'],
            endsAt: $dates['ends_at'],
            sourceUpdatedAt: $dates['source_updated_at'],
            problems: $problems,
        );
    }

    /**
     * filter_var() checks the address's form; FILTER_FLAG_EMAIL_UNICODE also accepts letters
     * outside ASCII before the @, such as "åsa@example.com" (D11).
     *
     * @return list<Problem>
     */
    private static function checkEmail(string $email): array
    {
        // An empty email is missing_field, not invalid_email (D7).
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false) {
            return [];
        }

        return [new Problem(Reason::InvalidEmail, "email \"{$email}\" is not a valid address")];
    }

    /**
     * Every column is required (D14). A wrong field count (D16) and a role or status that
     * isn't one of the brief's (D2, D12) are reported as missing_field too.
     *
     * @param array<string, string> $fields the normalised values, by column name
     * @return list<Problem>
     */
    private static function checkRequiredFields(CsvRecord $record, array $fields): array
    {
        $problems = [];
        if ($record->problem !== null) {
            $problems[] = new Problem(Reason::MissingField, $record->problem);
        }
        foreach ($fields as $column => $value) {
            if ($value === '') {
                $problems[] = new Problem(Reason::MissingField, "{$column} is empty");
            }
        }
        // in_array() with true compares with ===, so no type juggling.
        if ($fields['role'] !== '' && !in_array($fields['role'], self::ROLES, true)) {
            $problems[] = self::notOneOf('role', $fields['role'], self::ROLES);
        }
        if ($fields['status'] !== '' && !in_array($fields['status'], self::STATUSES, true)) {
            $problems[] = self::notOneOf('status', $fields['status'], self::STATUSES);
        }

        return $problems;
    }

    /**
     * A date that is there but can't be read is bad_date. An empty one is already missing_field.
     *
     * @param array<string, string> $fields
     * @param array<string, ?DateTimeImmutable> $dates
     * @return list<Problem>
     */
    private static function checkDates(array $fields, array $dates): array
    {
        $problems = [];
        foreach ($dates as $column => $date) {
            if ($date === null && $fields[$column] !== '') {
                $problems[] = new Problem(
                    Reason::BadDate,
                    "{$column} \"{$fields[$column]}\" is not a valid Pacific/Auckland date and time",
                );
            }
        }

        return $problems;
    }

    /**
     * Ending when it starts is allowed (D14). Checked only when both dates could be read.
     *
     * @return list<Problem>
     */
    private static function checkOrder(?DateTimeImmutable $startsAt, ?DateTimeImmutable $endsAt): array
    {
        if ($startsAt === null || $endsAt === null || $endsAt >= $startsAt) {
            return [];
        }

        return [new Problem(Reason::EndsBeforeStart, 'ends_at is before starts_at')];
    }

    /**
     * @param list<string> $allowed
     */
    private static function notOneOf(string $column, string $value, array $allowed): Problem
    {
        return new Problem(
            Reason::MissingField,
            "{$column} \"{$value}\" is not one of " . implode(', ', $allowed),
        );
    }
}
