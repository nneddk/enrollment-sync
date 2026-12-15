<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Slow;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\Reason;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The brief's 200,000-row file under memory_limit=128M, through the real `bin/sync import`.
 * Slow, so the default run leaves it out: run it with `vendor/bin/phpunit --group slow`.
 */
#[Group('slow')]
final class LargeImportTest extends TestCase
{
    private const ROWS = 200_000;

    private const MEMORY_LIMIT_MIB = 128;

    private static string $csv;

    private PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$csv = tempnam(sys_get_temp_dir(), 'large');
        exec(self::command([__DIR__ . '/generate-messy-csv.php', self::$csv]), result_code: $exitCode);
        if ($exitCode !== 0) {
            throw new RuntimeException("The generator failed with exit code {$exitCode}.");
        }
    }

    public static function tearDownAfterClass(): void
    {
        unlink(self::$csv);
    }

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));
        Schema::create($this->pdo);
        $this->pdo->exec('TRUNCATE enrolments, users RESTART IDENTITY');
    }

    public function testADryRunStaysWithinTheMemoryLimit(): void
    {
        $this->import('Dry run', '--dry-run');

        self::assertSame(0, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testAnImportStaysWithinTheMemoryLimit(): void
    {
        $json = $this->import('Import');

        self::assertSame(
            substr_count($json, '"action":"create"'),
            $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn(),
        );
    }

    /**
     * Runs `bin/sync import` on the large file in a process of its own, under the memory limit,
     * reports its peak memory and time on stderr, and returns its JSON output.
     */
    private function import(string $label, string ...$options): string
    {
        $stdoutFile = tempnam(sys_get_temp_dir(), 'out');
        $stderrFile = tempnam(sys_get_temp_dir(), 'err');
        $command = self::command([
            '-d',
            'memory_limit=' . self::MEMORY_LIMIT_MIB . 'M',
            '-d',
            'auto_prepend_file=' . __DIR__ . '/report-peak-memory.php',
            dirname(__DIR__, 2) . '/bin/sync',
            'import',
            '--file',
            self::$csv,
            ...$options,
        ]);

        $start = hrtime(true);
        $redirects = ' > ' . escapeshellarg($stdoutFile) . ' 2> ' . escapeshellarg($stderrFile);
        exec($command . $redirects, result_code: $exitCode);
        $seconds = (hrtime(true) - $start) / 1e9;
        $json = file_get_contents($stdoutFile);
        $stderr = file_get_contents($stderrFile);
        unlink($stdoutFile);
        unlink($stderrFile);

        // PHP's own errors, such as running out of memory, go to stdout in the CLI.
        self::assertSame(0, $exitCode, $stderr . substr($json, -1000));
        self::assertSame(1, preg_match('/^peak_memory_bytes=(\d+)\n$/', $stderr, $match), $stderr);
        $peakMib = (int) $match[1] / 1024 / 1024;
        fwrite(STDERR, sprintf(
            "\n%s of %s rows: peak memory %.1f MiB (limit %d MiB), %.1f s\n",
            $label,
            number_format(self::ROWS),
            $peakMib,
            self::MEMORY_LIMIT_MIB,
            $seconds,
        ));
        self::assertLessThan(self::MEMORY_LIMIT_MIB, $peakMib);

        self::assertStringStartsWith('{"rows":[{"line":1,', $json);
        self::assertStringEndsWith('}]}', $json);
        self::assertSame(self::ROWS, substr_count($json, '{"line":'));
        foreach (Reason::cases() as $reason) {
            self::assertStringContainsString("\"reason\":\"{$reason->value}\"", $json);
        }

        return $json;
    }

    /**
     * @param list<string> $args
     */
    private static function command(array $args): string
    {
        return implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, ...$args]));
    }
}
