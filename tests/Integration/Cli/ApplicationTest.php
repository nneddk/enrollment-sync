<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Cli;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Cli\ExitCode;
use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase
{
    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        $this->stdout = fopen('php://memory', 'w+');
        $this->stderr = fopen('php://memory', 'w+');
    }

    public function testNoCommandIsABadArgumentsError(): void
    {
        $exitCode = $this->runSync([]);

        self::assertSame(ExitCode::BadArguments, $exitCode);
        self::assertStringContainsString('No command given.', $this->stderrText());
        self::assertStringContainsString('Usage: php bin/sync <command>', $this->stderrText());
    }

    public function testUnknownCommandIsABadArgumentsError(): void
    {
        $exitCode = $this->runSync(['make-coffee']);

        self::assertSame(ExitCode::BadArguments, $exitCode);
        self::assertStringContainsString('Unknown command "make-coffee".', $this->stderrText());
    }

    public function testCreateSchemaCanRunTwice(): void
    {
        ConnectionFactory::create(DbConfig::fromEnvironment(getenv()))
            ->exec('DROP TABLE IF EXISTS enrolments, users');

        self::assertSame(ExitCode::Success, $this->runSync(['create-schema']));
        self::assertSame(ExitCode::Success, $this->runSync(['create-schema']));
        self::assertSame("Schema is ready.\nSchema is ready.\n", $this->stdoutText());
        self::assertSame('', $this->stderrText());
    }

    public function testCreateSchemaRejectsExtraArguments(): void
    {
        $exitCode = $this->runSync(['create-schema', '--force']);

        self::assertSame(ExitCode::BadArguments, $exitCode);
        self::assertStringContainsString('create-schema takes no arguments.', $this->stderrText());
    }

    public function testMissingEnvironmentVariableIsARuntimeErrorThatNamesIt(): void
    {
        $env = getenv();
        unset($env['DB_HOST']);

        $exitCode = $this->runSync(['create-schema'], $env);

        self::assertSame(ExitCode::RuntimeError, $exitCode);
        self::assertSame(
            "Error: Missing required environment variable(s): DB_HOST\n",
            $this->stderrText(),
        );
    }

    public function testDatabaseFailureIsARuntimeError(): void
    {
        $env = ['DB_PASSWORD' => 'wrong-password'] + getenv();

        $exitCode = $this->runSync(['create-schema'], $env);

        self::assertSame(ExitCode::RuntimeError, $exitCode);
        self::assertStringContainsString('password authentication failed', $this->stderrText());
    }

    public function testTheScriptExitsWithTheApplicationsExitCode(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' bin/sync 2>/dev/null', $output, $exitCode);
        self::assertSame(2, $exitCode);

        exec(escapeshellarg(PHP_BINARY) . ' bin/sync create-schema', $output, $exitCode);
        self::assertSame(0, $exitCode);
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
}
