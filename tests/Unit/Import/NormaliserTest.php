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

    public function testRejectsAValueThatIsNotUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('not valid UTF-8');

        Normaliser::email("jane\xFF@example.com");
    }
}
