<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\Applier;
use EnrolmentSync\Import\DiffPlanner;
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
          import --file <csv> [--dry-run] [--format=json|text]
                         Import a CSV file. --dry-run shows what would happen and writes nothing.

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
                'import' => $this->import(ImportOptions::parse(array_slice($args, 1))),
                default => $this->usageError("Unknown command \"{$args[0]}\"."),
            };
        } catch (UsageException $e) {
            return $this->usageError($e->getMessage());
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

    private function import(ImportOptions $options): ExitCode
    {
        // Problems with the file are reported before the database is touched.
        CsvReader::open($options->file);
        $pdo = ConnectionFactory::create(DbConfig::fromEnvironment($this->env));
        if (!Schema::exists($pdo)) {
            throw new RuntimeException("The database tables don't exist yet. Run: php bin/sync create-schema");
        }
        $output = match ($options->format) {
            'json' => new JsonOutput($this->stdout),
            'text' => new TextOutput($this->stdout, $options->dryRun),
        };

        if ($options->dryRun) {
            // In a READ ONLY transaction PostgreSQL itself refuses any write, so a dry run can't
            // change the data, whatever the code does.
            $pdo->beginTransaction();
            try {
                $pdo->exec('SET TRANSACTION READ ONLY');
                (new DiffPlanner($pdo))->plan($options->file, $output);
            } finally {
                $pdo->rollBack();
            }
        } else {
            (new Applier($pdo))->apply($options->file, output: $output);
        }
        $output->finish();

        return ExitCode::Success;
    }

    private function usageError(string $message): ExitCode
    {
        fwrite($this->stderr, $message . "\n\n" . self::USAGE);

        return ExitCode::BadArguments;
    }
}
