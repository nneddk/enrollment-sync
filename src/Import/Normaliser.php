<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use InvalidArgumentException;
use Normalizer;

/**
 * Puts field values into one standard form before they are validated or compared, so that
 * "USER15@EXAMPLE.COM" and "user15@example.com" count as the same person.
 *
 * Pure functions: no state, no database. Values come from CsvReader, so they are valid UTF-8.
 */
final class Normaliser
{
    /**
     * Trims and lowercases the whole address (D11). Whether it is a valid address is the
     * validator's job.
     *
     * @throws InvalidArgumentException if the value isn't valid UTF-8
     */
    public static function email(string $email): string
    {
        return mb_strtolower(self::trim($email), 'UTF-8');
    }

    /**
     * Normalises a first or last name for display (D9). A name that ends up empty is
     * reported as missing_field by the validator.
     *
     * @throws InvalidArgumentException if the value isn't valid UTF-8
     */
    public static function name(string $name): string
    {
        // Control characters (\p{Cc}), such as a stray NUL or escape byte, are removed. The
        // (?!\s) skips whitespace ones like tab, which the next step turns into spaces.
        $name = self::replace('/(?!\s)\p{Cc}/u', '', $name);

        // Each run of whitespace (spaces, tabs, line breaks, non-breaking spaces) becomes one space.
        $name = self::trim(self::replace('/\s+/u', ' ', $name));

        // A name in all capitals or all lower case is title-cased: "JANE" and "jane" become
        // "Jane". Mixed case, such as "McDonald", is kept as given, since it is probably
        // deliberate. Known limits of PHP's title case: "mcdonald" becomes "Mcdonald", and
        // "o'brien" becomes "O'brien", because a letter after an apostrophe stays lower case.
        if ($name === mb_strtoupper($name, 'UTF-8') || $name === mb_strtolower($name, 'UTF-8')) {
            $name = mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
        }

        // Unicode NFC: a letter followed by a combining accent, such as "a" plus a combining
        // macron, becomes the single character "ā". The same name typed either way is then
        // stored, and compared, as the same bytes.
        $name = Normalizer::normalize($name, Normalizer::FORM_C);
        if ($name === false) {
            // Only invalid UTF-8 makes normalize() fail, and replace() has already rejected that.
            throw new InvalidArgumentException('Value is not valid UTF-8');
        }

        return $name;
    }

    /**
     * Trims and uppercases, so " cs101" and "CS101" are the same course (D12).
     *
     * @throws InvalidArgumentException if the value isn't valid UTF-8
     */
    public static function courseCode(string $courseCode): string
    {
        return mb_strtoupper(self::trim($courseCode), 'UTF-8');
    }

    /**
     * Trims and lowercases, so "Teacher " is read as "teacher" (D12). Whether it is one of the
     * brief's roles is the validator's job (D2).
     *
     * @throws InvalidArgumentException if the value isn't valid UTF-8
     */
    public static function role(string $role): string
    {
        return mb_strtolower(self::trim($role), 'UTF-8');
    }

    /**
     * Trims and lowercases, so "Active" is read as "active" (D12). Whether it is one of the
     * brief's statuses is the validator's job (D2).
     *
     * @throws InvalidArgumentException if the value isn't valid UTF-8
     */
    public static function status(string $status): string
    {
        return mb_strtolower(self::trim($status), 'UTF-8');
    }

    /**
     * Removes whitespace from both ends. Unlike PHP's trim(), this includes Unicode whitespace,
     * such as the non-breaking space that Windows-1252 exports often contain.
     *
     * @throws InvalidArgumentException if the value isn't valid UTF-8
     */
    private static function trim(string $value): string
    {
        return self::replace('/^\s+|\s+$/u', '', $value);
    }

    /**
     * preg_replace(), but throwing instead of returning null. The patterns here use the u flag,
     * which reads the value as UTF-8 and lets \s match Unicode whitespace. With that flag,
     * a value that isn't valid UTF-8 makes preg_replace() fail.
     *
     * @throws InvalidArgumentException if the value isn't valid UTF-8
     */
    private static function replace(string $pattern, string $replacement, string $value): string
    {
        $result = preg_replace($pattern, $replacement, $value);
        if ($result === null) {
            throw new InvalidArgumentException('Value is not valid UTF-8: ' . preg_last_error_msg());
        }

        return $result;
    }
}
