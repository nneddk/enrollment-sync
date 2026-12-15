<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Cli;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Cli\ExitCode;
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

    public function testTheScriptExitsWithTheApplicationsExitCode(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' bin/sync 2>/dev/null', $output, $exitCode);

        self::assertSame(2, $exitCode);
    }

    /**
     * @param list<string> $args
     * @param array<string, string>|null $env defaults to the real environment
     */
    private function runSync(array $args, ?array $env = null): ExitCode
    {
        return (new Application($env ?? getenv(), $this->stdout, $this->stderr))->run($args);
    }

    private function stderrText(): string
    {
        return stream_get_contents($this->stderr, offset: 0);
    }
}
