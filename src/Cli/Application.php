<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

/**
 * The bin/sync command line: picks the command, runs it and returns the exit code.
 */
final class Application
{
    private const USAGE = <<<'TEXT'
        Usage: php bin/sync <command>

        TEXT;

    /**
     * @param array<string, string> $env environment variables, e.g. from getenv()
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private readonly array $env,
        private $stdout,
        private $stderr,
    ) {
    }

    /**
     * @param list<string> $args the command-line arguments, without the script name
     */
    public function run(array $args): ExitCode
    {
        return match ($args[0] ?? null) {
            null => $this->usageError('No command given.'),
            default => $this->usageError("Unknown command \"{$args[0]}\"."),
        };
    }

    private function usageError(string $message): ExitCode
    {
        fwrite($this->stderr, $message . "\n\n" . self::USAGE);

        return ExitCode::BadArguments;
    }
}
