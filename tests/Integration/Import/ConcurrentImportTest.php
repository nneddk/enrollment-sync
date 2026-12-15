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

    public function testConcurrentImportsOfOlderAndNewerFilesKeepTheNewerData(): void
    {
        $older = $this->csv(...self::users(200, ['status' => 'active', 'first_name' => 'Old']));
        $newer = $this->csv(...self::users(200, [
            'status' => 'suspended',
            'first_name' => 'New',
            'source_updated_at' => '2026-02-11T08:00:00',
        ]));

        $results = $this->runTogether($older, $newer);

        // Whichever ran second either updated everything (newer second) or skipped it as
        // stale_source (older second); either way, each row was created once.
        self::assertSame(200, $results[0]['create'] + $results[1]['create']);
        self::assertSame(
            [['suspended', 'New', '2026-02-10 19:00:00+00', 200]],
            $this->pdo->query(
                'SELECT e.status, u.first_name, e.source_updated_at, count(*)
                 FROM enrolments e JOIN users u ON u.id = e.user_id
                 GROUP BY 1, 2, 3',
            )->fetchAll(PDO::FETCH_NUM),
        );
    }

    public function testConcurrentImportsOfTheSameFileCreateEachRowOnce(): void
    {
        $file = $this->csv(...self::users(200, []));

        $results = $this->runTogether($file, $file);

        // The second import waited for the first, then found every row already stored.
        self::assertSame([200, 200], [
            $results[0]['create'] + $results[1]['create'],
            $results[0]['unchanged'] + $results[1]['unchanged'],
        ]);
        self::assertSame(200, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
        self::assertSame(200, $this->pdo->query('SELECT count(*) FROM users')->fetchColumn());
    }

    /**
     * Rows for $count users, user1@example.com onwards, each with the same changed values.
     *
     * @param array<string, string> $values
     * @return list<array<string, string>>
     */
    private static function users(int $count, array $values): array
    {
        return array_map(
            static fn (int $n): array => ['email' => "user{$n}@example.com", ...$values],
            range(1, $count),
        );
    }

    /**
     * Starts an import of each file at the same time, and waits for both.
     *
     * @return list<array<string, int>> each import's counts by action
     */
    private function runTogether(string $first, string $second): array
    {
        $imports = [$this->start($first), $this->start($second)];

        $results = [];
        foreach ($imports as $import) {
            [$exitCode, $output] = $this->finish($import);
            self::assertSame(0, $exitCode, $output);
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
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
