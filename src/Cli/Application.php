<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use RuntimeException;

/**
 * The bin/sync command line: picks the command, runs it and returns the exit code.
 */
final class Application
{
    private const USAGE = <<<'TEXT'
        Usage: php bin/sync <command>

        Commands:
          create-schema  Create the database tables if they don't exist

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
        try {
            return match ($args[0] ?? null) {
                null => $this->usageError('No command given.'),
                'create-schema' => $this->createSchema(array_slice($args, 1)),
                default => $this->usageError("Unknown command \"{$args[0]}\"."),
            };
        } catch (RuntimeException $e) {
            // Expected failures (config, database, files). Bugs such as a TypeError are
            // not RuntimeExceptions, so they still crash with a full stack trace.
            fwrite($this->stderr, 'Error: ' . $e->getMessage() . "\n");

            return ExitCode::RuntimeError;
        }
    }

    /**
     * @param list<string> $args the arguments after the command name
     */
    private function createSchema(array $args): ExitCode
    {
        if ($args !== []) {
            return $this->usageError('create-schema takes no arguments.');
        }

        $pdo = ConnectionFactory::create(DbConfig::fromEnvironment($this->env));
        Schema::create($pdo);
        fwrite($this->stdout, "Schema is ready.\n");

        return ExitCode::Success;
    }

    private function usageError(string $message): ExitCode
    {
        fwrite($this->stderr, $message . "\n\n" . self::USAGE);

        return ExitCode::BadArguments;
    }
}
