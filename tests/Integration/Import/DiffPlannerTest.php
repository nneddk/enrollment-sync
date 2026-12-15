<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Import;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\AucklandTime;
use EnrolmentSync\Import\DiffPlanner;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\PlanSink;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class DiffPlannerTest extends TestCase
{
    private const SAMPLE = __DIR__ . '/../../../sample/enrolments_sample.csv';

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

    public function testPlansTheSampleFileAgainstAnEmptyDatabase(): void
    {
        $rows = $this->plan(self::SAMPLE);

        $expected = array_fill(1, 36, 'create ok');
        $expected[5] = 'skip invalid_email';
        $expected[10] = 'skip missing_field';
        $expected[15] = 'conflict role_conflict_in_file';
        $expected[16] = 'conflict role_conflict_in_file';
        self::assertSame($expected, self::actions($rows));
    }

    public function testMarksOnlyTheRowThatWinsTheNameAsWinningIt(): void
    {
        $rows = $this->plan($this->csv(
            [],
            ['first_name' => 'Anna', 'course_code' => 'BIO150', 'source_updated_at' => '2026-02-11T08:00:00'],
        ));

        self::assertFalse($rows[1]->winsName);
        self::assertTrue($rows[2]->winsName);
    }

    public function testCreatesAnEnrolmentThatIsNotStored(): void
    {
        $this->seed(['course_code' => 'BIO150']);

        $rows = $this->plan($this->csv([]));

        self::assertSame([1 => 'create ok'], self::actions($rows));
    }

    public function testLeavesAnEnrolmentWithTheSameDataUnchanged(): void
    {
        $this->seed([]);

        $rows = $this->plan($this->csv([]));

        self::assertSame([1 => 'unchanged ok'], self::actions($rows));
        self::assertSame([], $rows[1]->changedFields);
    }

    public function testUpdatesAnEnrolmentWithDifferentDataAndTheSameTimestamp(): void
    {
        $this->seed(['status' => 'suspended']);

        $rows = $this->plan($this->csv([]));

        self::assertSame([1 => 'update ok'], self::actions($rows));
        self::assertSame(['status'], $rows[1]->changedFields);
    }

    public function testUpdatesEveryChangedFieldFromANewerRow(): void
    {
        $this->seed([]);

        // A newer file can change the role: it is part of the enrolment, not its identity (D13).
        $rows = $this->plan($this->csv([
            'role' => 'teacher',
            'starts_at' => '2026-03-03T09:00:00',
            'ends_at' => '2026-11-03T17:00:00',
            'status' => 'suspended',
            'source_updated_at' => '2026-02-11T08:00:00',
        ]));

        self::assertSame([1 => 'update ok'], self::actions($rows));
        self::assertSame(['role', 'starts_at', 'ends_at', 'status', 'source_updated_at'], $rows[1]->changedFields);
    }

    public function testUpdatesTheTimestampOfANewerRowWithTheSameData(): void
    {
        $this->seed([]);

        $rows = $this->plan($this->csv(['source_updated_at' => '2026-02-11T08:00:00']));

        // D26: the newer timestamp is stored.
        self::assertSame([1 => 'update ok'], self::actions($rows));
        self::assertSame(['source_updated_at'], $rows[1]->changedFields);
    }

    public function testSkipsARowOlderThanTheStoredEnrolment(): void
    {
        $this->seed(['source_updated_at' => '2026-02-10T08:00:00.000001']);

        $rows = $this->plan($this->csv(['status' => 'suspended']));

        self::assertSame([1 => 'skip stale_source'], self::actions($rows));
        self::assertFalse($rows[1]->winsName);
    }

    public function testCountsANameChangeOnTheRowThatWinsTheName(): void
    {
        $this->seed([]);

        // The same timestamp as the stored user: not older, so the name counts (D10).
        $rows = $this->plan($this->csv(['first_name' => 'Anna', 'last_name' => 'Leigh']));

        self::assertSame([1 => 'update ok'], self::actions($rows));
        self::assertSame(['first_name', 'last_name'], $rows[1]->changedFields);
        self::assertTrue($rows[1]->winsName);
    }

    public function testIgnoresTheNameOnARowThatDoesNotWinIt(): void
    {
        $this->seed([]);
        $this->seed(['course_code' => 'BIO150']);

        $rows = $this->plan($this->csv(
            ['first_name' => 'Anna'],
            // Newer, so this row's name, the stored one, wins.
            ['course_code' => 'BIO150', 'source_updated_at' => '2026-02-12T08:00:00'],
        ));

        self::assertSame([1 => 'unchanged ok', 2 => 'update ok'], self::actions($rows));
        self::assertSame(['source_updated_at'], $rows[2]->changedFields);
    }

    public function testIgnoresTheNameOnARowOlderThanTheStoredUser(): void
    {
        // The user is stored from a newer row in another course.
        $this->seed(['course_code' => 'BIO150', 'source_updated_at' => '2026-02-12T08:00:00']);
        $this->seed([]);

        $rows = $this->plan($this->csv(['first_name' => 'Anna']));

        self::assertSame([1 => 'unchanged ok'], self::actions($rows));
    }

    public function testComparesEveryBatchWithTheDatabaseAndKeepsFileOrder(): void
    {
        $this->seed(['email' => 'ana@example.com']);
        $this->seed(['email' => 'eve@example.com', 'status' => 'suspended']);

        $sink = $this->collectingSink();
        (new DiffPlanner($this->pdo, batchSize: 2))->plan($this->csv(
            ['email' => 'ana@example.com'],
            ['email' => 'ben@example.com'],
            ['email' => 'cat@example.com'],
            ['email' => 'not an email'],
            ['email' => 'eve@example.com'],
        ), $sink);

        self::assertSame([
            1 => 'unchanged ok',
            2 => 'create ok',
            3 => 'create ok',
            4 => 'skip invalid_email',
            5 => 'update ok',
        ], self::actions($sink->rows));
    }

    public function testGivesTheSamePlanTheSameHash(): void
    {
        $planner = new DiffPlanner($this->pdo);

        $hash = $planner->plan(self::SAMPLE, $this->collectingSink());

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        self::assertSame($hash, $planner->plan(self::SAMPLE, $this->collectingSink()));
    }

    public function testChangesTheHashWhenARowsActionChanges(): void
    {
        $planner = new DiffPlanner($this->pdo);
        $file = $this->csv([]);
        $before = $planner->plan($file, $this->collectingSink());

        // Row 1 goes from create to unchanged.
        $this->seed([]);

        self::assertNotSame($before, $planner->plan($file, $this->collectingSink()));
    }

    public function testChangesTheHashWhenTheFileChanges(): void
    {
        $planner = new DiffPlanner($this->pdo);

        // The same actions and reasons, from different bytes.
        $first = $planner->plan($this->csv(['first_name' => 'Ana']), $this->collectingSink());
        $second = $planner->plan($this->csv(['first_name' => 'ANA']), $this->collectingSink());

        self::assertNotSame($first, $second);
    }

    public function testAReadOnlyPlanGivesTheSameResultAndHash(): void
    {
        $sink = $this->collectingSink();

        $hash = (new DiffPlanner($this->pdo))->planReadOnly(self::SAMPLE, $sink);

        self::assertEquals($this->plan(self::SAMPLE), $sink->rows);
        self::assertSame((new DiffPlanner($this->pdo))->plan(self::SAMPLE, $this->collectingSink()), $hash);
        self::assertFalse($this->pdo->inTransaction());
    }

    public function testAReadOnlyPlanRefusesWrites(): void
    {
        $pdo = $this->pdo;
        $sink = new class ($pdo) implements PlanSink {
            public function __construct(private PDO $pdo)
            {
            }

            public function add(PlannedRow $row): void
            {
                $this->pdo->exec("INSERT INTO users (email, first_name, last_name, source_updated_at)
                    VALUES ('x@example.com', 'X', 'Y', now())");
            }
        };

        try {
            (new DiffPlanner($pdo))->planReadOnly(self::SAMPLE, $sink);
            self::fail('The write was allowed.');
        } catch (PDOException $e) {
            self::assertSame('25006', $e->getCode()); // read_only_sql_transaction
        }
        self::assertFalse($pdo->inTransaction());
        self::assertSame(0, $pdo->query('SELECT count(*) FROM users')->fetchColumn());
    }

    /**
     * @return array<int, PlannedRow> keyed by line
     */
    private function plan(string $path): array
    {
        $sink = $this->collectingSink();
        (new DiffPlanner($this->pdo))->plan($path, $sink);

        return $sink->rows;
    }

    /**
     * A sink that keeps every row, keyed by line, and fails the test if a line comes out of order.
     */
    private function collectingSink(): PlanSink
    {
        return new class implements PlanSink {
            /** @var array<int, PlannedRow> */
            public array $rows = [];

            public function add(PlannedRow $row): void
            {
                TestCase::assertGreaterThan(array_key_last($this->rows) ?? 0, $row->row->line);
                $this->rows[$row->row->line] = $row;
            }
        };
    }

    /**
     * Writes a CSV file with the brief's header and one data row per array of changed values.
     *
     * @param array<string, string> ...$rows
     */
    private function csv(array ...$rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'plan');
        $this->files[] = $path;
        $lines = [implode(',', array_keys(self::ROW))];
        foreach ($rows as $values) {
            $lines[] = implode(',', [...self::ROW, ...$values]);
        }
        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }

    /**
     * Stores the enrolment, and its user if new, that a row with these values would create.
     * Dates are written as in the file, in Auckland time.
     *
     * @param array<string, string> $values the values that differ from ROW
     */
    private function seed(array $values): void
    {
        $row = [...self::ROW, ...$values];
        $utc = static fn (string $local): string => AucklandTime::toUtc($local)->format('Y-m-d H:i:s.uP');

        $user = $this->pdo->prepare(
            'INSERT INTO users (email, first_name, last_name, source_updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT (email) DO UPDATE SET email = excluded.email
             RETURNING id',
        );
        $user->execute([$row['email'], $row['first_name'], $row['last_name'], $utc($row['source_updated_at'])]);

        $this->pdo->prepare(
            'INSERT INTO enrolments (user_id, course_code, role, starts_at, ends_at, status, source_updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
        )->execute([
            $user->fetchColumn(),
            $row['course_code'],
            $row['role'],
            $utc($row['starts_at']),
            $utc($row['ends_at']),
            $row['status'],
            $utc($row['source_updated_at']),
        ]);
    }

    /**
     * @param array<int, PlannedRow> $rows
     * @return array<int, string> "action reason" by line
     */
    private static function actions(array $rows): array
    {
        return array_map(
            static fn (PlannedRow $row): string => "{$row->action->value} {$row->reason->value}",
            $rows,
        );
    }
}
