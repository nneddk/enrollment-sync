<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Cli;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Cli\ExitCode;
use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportCommandTest extends TestCase
{
    private const SAMPLE = 'sample/enrolments_sample.csv';

    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    private PDO $pdo;

    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    /** @var list<string> temporary files, deleted after each test */
    private array $files = [];

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));
        Schema::create($this->pdo);
        $this->pdo->exec('TRUNCATE enrolments, users RESTART IDENTITY');
        $this->stdout = fopen('php://memory', 'w+');
        $this->stderr = fopen('php://memory', 'w+');
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            unlink($file);
        }
    }

    public function testPrintsExactlyTheBriefsJsonForADryRun(): void
    {
        $file = $this->csv('jane@example.com,Jane,Doe,CS101,student,2026-03-02,2026-11-02,active,2026-02-02');

        $exitCode = $this->runSync(['import', '--file', $file, '--dry-run']);

        self::assertSame(ExitCode::Success, $exitCode);
        self::assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"}]}', $this->stdoutText());
        self::assertSame('', $this->stderrText());
    }

    public function testPrintsTheSampleFilesDryRun(): void
    {
        $this->runSync(['import', '--file', self::SAMPLE, '--dry-run']);

        $rows = array_fill(1, 36, ['create', 'ok']);
        $rows[5] = ['skip', 'invalid_email'];
        $rows[10] = ['skip', 'missing_field'];
        $rows[15] = ['conflict', 'role_conflict_in_file'];
        $rows[16] = ['conflict', 'role_conflict_in_file'];
        $expected = [];
        foreach ($rows as $line => [$action, $reason]) {
            $expected[] = "{\"line\":{$line},\"action\":\"{$action}\",\"reason\":\"{$reason}\"}";
        }
        self::assertSame('{"rows":[' . implode(',', $expected) . ']}', $this->stdoutText());
        self::assertStringContainsString(
            '{"line":4,"action":"create","reason":"ok"},{"line":5,"action":"skip","reason":"invalid_email"},',
            $this->stdoutText(),
        );
    }

    public function testADryRunWritesNothing(): void
    {
        $this->runSync(['import', '--file', self::SAMPLE]);
        $this->pdo->exec("UPDATE enrolments SET status = 'suspended'");
        $before = $this->snapshot();

        $exitCode = $this->runSync(['import', '--file', self::SAMPLE, '--dry-run']);

        self::assertSame(ExitCode::Success, $exitCode);
        self::assertSame($before, $this->snapshot());
    }

    public function testAnImportWithoutDryRunWritesAndPrintsTheSameJson(): void
    {
        $file = $this->csv('jane@example.com,Jane,Doe,CS101,student,2026-03-02,2026-11-02,active,2026-02-02');

        $exitCode = $this->runSync(['import', '--file', $file]);

        self::assertSame(ExitCode::Success, $exitCode);
        self::assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"}]}', $this->stdoutText());
        self::assertSame(1, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testPrintsAnEmptyListForAFileWithoutDataRows(): void
    {
        $this->runSync(['import', '--file', $this->csv(), '--dry-run']);

        self::assertSame('{"rows":[]}', $this->stdoutText());
    }

    public function testPrintsASummaryWithTheTextFormat(): void
    {
        $this->runSync(['import', '--file', self::SAMPLE, '--dry-run', '--format=text']);

        self::assertSame(
            "Line 5: skip invalid_email - email \"john@example.com@example.com\" is not a valid address\n"
            . "Line 10: skip missing_field - last_name is empty\n"
            . "Line 15: conflict role_conflict_in_file\n"
            . "Line 16: conflict role_conflict_in_file\n"
            . "\n"
            . "Dry run: nothing was written.\n"
            . "create: 32, update: 0, unchanged: 0, skip: 2, conflict: 2, total: 36\n",
            $this->stdoutText(),
        );
    }

    public function testTheTextFormatListsTheFieldsAnUpdateChanges(): void
    {
        $this->runSync(['import', '--file', $this->csv(
            'jane@example.com,Jane,Doe,CS101,student,2026-03-02,2026-11-02,active,2026-02-02',
        )]);
        $file = $this->csv(
            'jane@example.com,Jane,Doe,CS101,teacher,2026-03-02,2026-11-02,suspended,2026-02-03',
            'jane@example.com,Jane,Doe,CS102,student,2026-03-02,2026-11-02,active,2026-02-02',
        );
        $this->stdout = fopen('php://memory', 'w+');

        $this->runSync(['import', '--file', $file, '--format', 'text']);

        self::assertSame(
            "Line 1: update ok - changed: role, status, source_updated_at\n"
            . "\n"
            . "Import finished.\n"
            . "create: 1, update: 1, unchanged: 0, skip: 0, conflict: 0, total: 2\n",
            $this->stdoutText(),
        );
    }

    public function testTheTextFormatPrintsOnlyTheCountsWhenNoRowNeedsALook(): void
    {
        $this->runSync(['import', '--file', $this->csv(), '--dry-run', '--format=text']);

        self::assertSame(
            "Dry run: nothing was written.\n"
            . "create: 0, update: 0, unchanged: 0, skip: 0, conflict: 0, total: 0\n",
            $this->stdoutText(),
        );
    }

    public function testBadArgumentsExitWith2(): void
    {
        $exitCode = $this->runSync(['import', '--dry-run']);

        self::assertSame(ExitCode::BadArguments, $exitCode);
        self::assertStringContainsString('import needs --file <csv>.', $this->stderrText());
        self::assertStringContainsString('import --file <csv> [--dry-run] [--format=json|text]', $this->stderrText());
        self::assertSame('', $this->stdoutText());
    }

    public function testAMissingFileExitsWith1(): void
    {
        $exitCode = $this->runSync(['import', '--file', 'no-such-file.csv']);

        self::assertSame(ExitCode::RuntimeError, $exitCode);
        self::assertSame("Error: File not found: no-such-file.csv\n", $this->stderrText());
        self::assertSame('', $this->stdoutText());
    }

    public function testAFileMissingAColumnExitsWith1(): void
    {
        $file = $this->tempFile("email,first_name\njane@example.com,Jane\n");

        $exitCode = $this->runSync(['import', '--file', $file]);

        self::assertSame(ExitCode::RuntimeError, $exitCode);
        self::assertStringContainsString('Missing required column(s): last_name', $this->stderrText());
        self::assertSame('', $this->stdoutText());
    }

    public function testADatabaseErrorShowsNoStackTraceOrPassword(): void
    {
        $env = ['DB_PASSWORD' => 'wrong-secret-password'] + getenv();

        $exitCode = $this->runSync(['import', '--file', self::SAMPLE], $env);

        self::assertSame(ExitCode::RuntimeError, $exitCode);
        self::assertStringStartsWith('Error: ', $this->stderrText());
        self::assertStringContainsString('password authentication failed', $this->stderrText());
        self::assertStringNotContainsString('wrong-secret-password', $this->stderrText());
        self::assertStringNotContainsString('#0', $this->stderrText());
        self::assertSame(1, substr_count($this->stderrText(), "\n"));
        self::assertSame('', $this->stdoutText());
    }

    public function testADatabaseThatCantBeReachedExitsWith1(): void
    {
        $env = ['DB_HOST' => 'no-such-host.invalid'] + getenv();

        $exitCode = $this->runSync(['import', '--file', self::SAMPLE], $env);

        self::assertSame(ExitCode::RuntimeError, $exitCode);
        self::assertStringContainsString('no-such-host.invalid', $this->stderrText());
        self::assertSame(1, substr_count($this->stderrText(), "\n"));
    }

    public function testADryRunWithoutTheTablesComparesWithAnEmptyDatabase(): void
    {
        $this->runSync(['import', '--file', self::SAMPLE, '--dry-run']);
        $withEmptyTables = $this->stdoutText();
        $this->pdo->exec('DROP TABLE enrolments, users');
        $this->stdout = fopen('php://memory', 'w+');

        $exitCode = $this->runSync(['import', '--file', self::SAMPLE, '--dry-run']);

        self::assertSame(ExitCode::Success, $exitCode);
        self::assertSame($withEmptyTables, $this->stdoutText());
        self::assertSame('', $this->stderrText());
        self::assertFalse(Schema::exists($this->pdo));
    }

    public function testExplainsAMissingSchemaOnImport(): void
    {
        $this->pdo->exec('DROP TABLE enrolments, users');

        $exitCode = $this->runSync(['import', '--file', self::SAMPLE]);

        self::assertSame(ExitCode::RuntimeError, $exitCode);
        self::assertSame(
            "Error: The database tables don't exist yet. Run: php bin/sync create-schema\n",
            $this->stderrText(),
        );
        self::assertSame('', $this->stdoutText());
    }

    /**
     * @param list<string> $args
     * @param array<string, string>|null $env defaults to the real environment
     */
    private function runSync(array $args, ?array $env = null): ExitCode
    {
        return (new Application($env ?? getenv(), $this->stdout, $this->stderr))->run($args);
    }

    private function stdoutText(): string
    {
        return stream_get_contents($this->stdout, offset: 0);
    }

    private function stderrText(): string
    {
        return stream_get_contents($this->stderr, offset: 0);
    }

    /**
     * A CSV file with the brief's header and these data rows.
     */
    private function csv(string ...$rows): string
    {
        return $this->tempFile(implode("\n", [self::HEADER, ...$rows]) . "\n");
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cli');
        $this->files[] = $path;
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        return [
            'users' => $this->pdo->query('SELECT * FROM users ORDER BY id')->fetchAll(),
            'enrolments' => $this->pdo->query('SELECT * FROM enrolments ORDER BY id')->fetchAll(),
        ];
    }
}
