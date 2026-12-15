<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Import;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\Applier;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Imports run as separate PHP processes, each with its own database connection, as two people
 * importing at the same time would.
 */
final class ConcurrentImportTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/run-import.php';

    /** How long a helper process may take before the test gives up on it. */
    private const TIMEOUT_SECONDS = 30;

    /** A row's values, as written in the file; each test changes what it needs to. */
    private const ROW = [
        'email' => 'ana@example.com',
        'first_name' => 'Ana',
        'last_name' => 'Lee',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-02T09:00:00',
        'ends_at' => '2026-11-02T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-10T08:00:00',
    ];

    private PDO $pdo;

    /** @var list<string> temporary files, deleted after each test */
    private array $files = [];

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));
        Schema::create($this->pdo);
        $this->pdo->exec('TRUNCATE enrolments, users RESTART IDENTITY');
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            unlink($file);
        }
    }

    public function testAnImportWaitsWhileAnotherHoldsTheLock(): void
    {
        // Take the lock, as an import in progress would.
        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT pg_advisory_xact_lock(?)')->execute([Applier::LOCK_KEY]);

        $import = $this->start($this->csv([]));
        $this->waitUntil(
            fn (): bool => $this->pdo->query(
                "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted",
            )->fetchColumn() === 1,
            'the import to wait for the lock',
        );
        self::assertSame(0, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());

        $this->pdo->commit(); // releases the lock
        [$exitCode, $output] = $this->finish($import);

        self::assertSame(0, $exitCode, $output);
        self::assertSame(1, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    /**
     * Starts an import of the file in a new process.
     *
     * @return array{process: resource, stdout: resource, stderr: resource}
     */
    private function start(string $file): array
    {
        // An array command runs PHP directly, without a shell. The process gets this one's
        // environment, so it uses the test database too.
        $process = proc_open(
            [PHP_BINARY, self::SCRIPT, $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv(),
        );

        return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    /**
     * Waits for an import process to end.
     *
     * @param array{process: resource, stdout: resource, stderr: resource} $import
     * @return array{int, string} the exit code, and everything the process printed
     */
    private function finish(array $import): array
    {
        // Once proc_get_status() has seen the process end, only its result holds the exit code.
        $status = proc_get_status($import['process']);
        $this->waitUntil(
            static function () use ($import, &$status): bool {
                $status = proc_get_status($import['process']);

                return !$status['running'];
            },
            'the import to finish',
        );
        $output = stream_get_contents($import['stdout']) . stream_get_contents($import['stderr']);
        proc_close($import['process']);

        return [$status['exitcode'], $output];
    }

    private function waitUntil(callable $condition, string $what): void
    {
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                self::fail('Timed out waiting for ' . $what);
            }
            usleep(20_000);
        }
    }

    /**
     * Writes a CSV file with the brief's header and one data row per array of changed values.
     *
     * @param array<string, string> ...$rows
     */
    private function csv(array ...$rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'concurrent');
        $this->files[] = $path;
        $lines = [implode(',', array_keys(self::ROW))];
        foreach ($rows as $values) {
            $lines[] = implode(',', [...self::ROW, ...$values]);
        }
        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }
}
