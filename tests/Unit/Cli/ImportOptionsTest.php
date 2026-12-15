<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Cli;

use EnrolmentSync\Cli\ImportOptions;
use EnrolmentSync\Cli\UsageException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportOptionsTest extends TestCase
{
    public function testDefaultsToARealImportWithJsonOutput(): void
    {
        self::assertEquals(new ImportOptions('data.csv', false, 'json'), ImportOptions::parse(['--file', 'data.csv']));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function equivalentCommandLines(): array
    {
        return [
            'values as separate arguments' => [['--file', 'data.csv', '--dry-run', '--format', 'text']],
            'values after equals signs' => [['--file=data.csv', '--dry-run', '--format=text']],
            'another order' => [['--format=text', '--dry-run', '--file', 'data.csv']],
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('equivalentCommandLines')]
    public function testReadsOptionsInAnyOrderAndEitherForm(array $args): void
    {
        self::assertEquals(new ImportOptions('data.csv', true, 'text'), ImportOptions::parse($args));
    }

    public function testKeepsAnEqualsSignInsideTheFileName(): void
    {
        self::assertSame('a=b.csv', ImportOptions::parse(['--file=a=b.csv'])->file);
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function badCommandLines(): array
    {
        return [
            'no --file' => [['--dry-run'], 'import needs --file <csv>.'],
            '--file without a value' => [['--file'], '--file needs a value.'],
            '--file with an empty value' => [['--file='], '--file needs a value.'],
            'unknown option' => [['--file', 'a.csv', '--force'], 'Unknown argument "--force".'],
            'extra argument' => [['--file', 'a.csv', 'b.csv'], 'Unknown argument "b.csv".'],
            'unknown format' => [['--file', 'a.csv', '--format=xml'], '--format must be json or text, not "xml".'],
            'repeated option' => [['--file', 'a.csv', '--file', 'b.csv'], '--file is given more than once.'],
            'value for --dry-run' => [['--file', 'a.csv', '--dry-run=yes'], '--dry-run takes no value.'],
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('badCommandLines')]
    public function testRejectsABadCommandLine(array $args, string $message): void
    {
        $this->expectException(UsageException::class);
        $this->expectExceptionMessageIsOrContains($message);

        ImportOptions::parse($args);
    }
}
