<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use EnrolmentSync\Import\Normaliser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormaliserTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function emails(): array
    {
        return [
            'already normal' => ['jane@example.com', 'jane@example.com'],
            // The sample file's data rows 15 and 16 differ only in case.
            'all capitals' => ['USER15@EXAMPLE.COM', 'user15@example.com'],
            'spaces around' => ['  jane@example.com ', 'jane@example.com'],
            'tab and carriage return around' => ["\tjane@example.com\r", 'jane@example.com'],
            'non-breaking spaces around' => ["\u{00A0}jane@example.com\u{00A0}", 'jane@example.com'],
            'non-ASCII letters' => ["\u{00C5}SA@example.com", "\u{00E5}sa@example.com"],
            'no dot or plus folding' => ['Jane.Doe+maths@Gmail.com', 'jane.doe+maths@gmail.com'],
            'only spaces' => ['   ', ''],
        ];
    }

    #[DataProvider('emails')]
    public function testTrimsAndLowercasesEmails(string $raw, string $expected): void
    {
        self::assertSame($expected, Normaliser::email($raw));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function namesWithExtraWhitespace(): array
    {
        return [
            'spaces around' => ['  Jane ', 'Jane'],
            'double space' => ['Mary  Ann', 'Mary Ann'],
            'tab' => ["Mary\tAnn", 'Mary Ann'],
            // A quoted CSV field can span lines.
            'line break' => ["Mary\r\nAnn", 'Mary Ann'],
            'non-breaking space' => ["Mary\u{00A0}Ann\u{00A0}", 'Mary Ann'],
            'ends up empty' => [" \t ", ''],
        ];
    }

    #[DataProvider('namesWithExtraWhitespace')]
    public function testTrimsNamesAndCollapsesWhitespace(string $raw, string $expected): void
    {
        self::assertSame($expected, Normaliser::name($raw));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function namesWithControlCharacters(): array
    {
        return [
            'NUL inside' => ["Ja\x00ne", 'Jane'],
            'escape at the end' => ["Jane\x1B", 'Jane'],
            'delete' => ["\x7FJane", 'Jane'],
            'C1 control character' => ["Ja\u{009B}ne", 'Jane'],
            'between spaces' => ["Mary \x01 Ann", 'Mary Ann'],
            'ends up empty' => ["\x01\x02", ''],
        ];
    }

    #[DataProvider('namesWithControlCharacters')]
    public function testStripsControlCharactersFromNames(string $raw, string $expected): void
    {
        self::assertSame($expected, Normaliser::name($raw));
    }

    /**
     * Escapes, not literal letters, so the test shows exactly which code points go in and out.
     *
     * @return array<string, array{string, string}>
     */
    public static function namesInEitherUnicodeForm(): array
    {
        return [
            // "a" + combining macron (U+0304) becomes "ā" (U+0101).
            'combining macron' => ["Ta\u{0304}ne", "T\u{0101}ne"],
            'already composed' => ["T\u{0101}ne", "T\u{0101}ne"],
            // "e" + combining acute accent (U+0301) becomes "é" (U+00E9).
            'combining acute accent' => ["Rene\u{0301}e", "Ren\u{00E9}e"],
        ];
    }

    #[DataProvider('namesInEitherUnicodeForm')]
    public function testComposesAccentsInNames(string $raw, string $expected): void
    {
        self::assertSame($expected, Normaliser::name($raw));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function namesByCase(): array
    {
        return [
            'all capitals' => ['JANE', 'Jane'],
            'all lower case' => ['jane', 'Jane'],
            'mixed case kept' => ['McDonald', 'McDonald'],
            'unusual mixed case kept' => ['jANE', 'jANE'],
            // Known limit: there is no way to tell this was meant to be McDonald.
            'all lower case mcdonald' => ['mcdonald', 'Mcdonald'],
            // What PHP's title case produces: a letter after an apostrophe stays lower case.
            "all lower case o'brien" => ["o'brien", "O'brien"],
            "all capitals O'BRIEN" => ["O'BRIEN", "O'brien"],
            "mixed case O'Brien kept" => ["O'Brien", "O'Brien"],
            // A hyphen starts a new word.
            'hyphenated' => ['MARY-JANE', 'Mary-Jane'],
            'several words' => ['de la cruz', 'De La Cruz'],
            'collapsed whitespace, then title-cased' => ['MARY  ANN', 'Mary Ann'],
            'macrons kept' => ["T\u{0100}NE", "T\u{0101}ne"],
            'macron on the first letter' => ["\u{0101}perahama", "\u{0100}perahama"],
            'macrons in mixed case kept' => ["T\u{0101}ne", "T\u{0101}ne"],
            // Title-casing leaves "E" + combining acute; NFC afterwards composes it into "É".
            'all capitals with a combining accent' => ["E\u{0301}MILE", "\u{00C9}mile"],
        ];
    }

    #[DataProvider('namesByCase')]
    public function testTitleCasesNamesOnlyInAllCapitalsOrAllLowerCase(string $raw, string $expected): void
    {
        self::assertSame($expected, Normaliser::name($raw));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function courseCodes(): array
    {
        return [
            'already normal' => ['CS101', 'CS101'],
            'lower case' => ['cs101', 'CS101'],
            'spaces around' => [" Eng120\t", 'ENG120'],
            'only spaces' => ['  ', ''],
        ];
    }

    #[DataProvider('courseCodes')]
    public function testTrimsAndUppercasesCourseCodes(string $raw, string $expected): void
    {
        self::assertSame($expected, Normaliser::courseCode($raw));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rolesAndStatuses(): array
    {
        return [
            'already normal' => ['student', 'student'],
            'capitalised' => ['Teacher', 'teacher'],
            'all capitals with spaces' => ['  ASSISTANT ', 'assistant'],
            // Not one of the brief's values: kept, for the validator to reject.
            'unknown value' => [' Tutor', 'tutor'],
            'only spaces' => [' ', ''],
        ];
    }

    #[DataProvider('rolesAndStatuses')]
    public function testTrimsAndLowercasesRoles(string $raw, string $expected): void
    {
        self::assertSame($expected, Normaliser::role($raw));
    }

    #[DataProvider('rolesAndStatuses')]
    public function testTrimsAndLowercasesStatuses(string $raw, string $expected): void
    {
        self::assertSame($expected, Normaliser::status($raw));
    }

    public function testRejectsAValueThatIsNotUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('not valid UTF-8');

        Normaliser::email("jane\xFF@example.com");
    }
}
