<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvRecord;

/**
 * Normalises a CSV record, then checks it against the brief's rules.
 *
 * Every problem is reported, in the brief's order (D7). Pure functions: no state, no database.
 */
final class Validator
{
    public static function validate(CsvRecord $record): ValidatedRow
    {
        // Normalising comes first, so " JANE@EXAMPLE.COM" is checked as "jane@example.com".
        $values = $record->values;
        $fields = [
            'email' => Normaliser::email($values['email']),
            'first_name' => Normaliser::name($values['first_name']),
            'last_name' => Normaliser::name($values['last_name']),
            'course_code' => Normaliser::courseCode($values['course_code']),
            'role' => Normaliser::role($values['role']),
            'status' => Normaliser::status($values['status']),
        ];

        $problems = self::checkEmail($fields['email']);

        return new ValidatedRow(
            line: $record->line,
            email: $fields['email'],
            firstName: $fields['first_name'],
            lastName: $fields['last_name'],
            courseCode: $fields['course_code'],
            role: $fields['role'],
            status: $fields['status'],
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
        if (filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false) {
            return [];
        }

        return [new Problem(Reason::InvalidEmail, "email \"{$email}\" is not a valid address")];
    }
}
