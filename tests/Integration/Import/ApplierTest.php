<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Import;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\Applier;
use EnrolmentSync\Import\DiffPlanner;
use EnrolmentSync\Import\EnrolmentWriter;
use EnrolmentSync\Import\PlanChangedException;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\PlanSink;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\Validator;
use PDO;
use PHPUnit\Framework\TestCase;

final class ApplierTest extends TestCase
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

    public function testAppliesTheSampleFileToAnEmptyDatabase(): void
    {
        $result = (new Applier($this->pdo))->apply(self::SAMPLE);

        self::assertSame(
            ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
            $result->counts,
        );
        self::assertSame(32, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
        // user15's only rows are the role conflict, so user15 isn't stored.
        self::assertSame(32, $this->pdo->query('SELECT count(*) FROM users')->fetchColumn());
    }

    public function testSendsEveryRowToTheOutputInFileOrder(): void
    {
        $output = new class implements PlanSink {
            /** @var list<string> */
            public array $rows = [];

            public function add(PlannedRow $row): void
            {
                $this->rows[] = "{$row->row->line} {$row->action->value}";
            }
        };

        (new Applier($this->pdo, batchSize: 10))->apply(self::SAMPLE, output: $output);

        self::assertCount(36, $output->rows);
        self::assertSame(['1 create', '5 skip', '15 conflict', '36 create'], [
            $output->rows[0],
            $output->rows[4],
            $output->rows[14],
            $output->rows[35],
        ]);
    }

    public function testStoresTimestampsInUtc(): void
    {
        (new Applier($this->pdo))->apply(self::SAMPLE);

        // Data row 1: PHY210 from 2026-03-11T09:00 to 2026-11-11T17:00, updated 2026-02-11T08:00,
        // all Auckland daylight saving time (+13:00).
        self::assertSame([
            'starts_at' => '2026-03-10 20:00:00+00',
            'ends_at' => '2026-11-11 04:00:00+00',
            'source_updated_at' => '2026-02-10 19:00:00+00',
        ], $this->pdo->query(
            "SELECT e.starts_at, e.ends_at, e.source_updated_at
             FROM enrolments e JOIN users u ON u.id = e.user_id
             WHERE u.email = 'user1@example.com' AND e.course_code = 'PHY210'",
        )->fetch());
    }

    public function testStoresNormalisedValues(): void
    {
        (new Applier($this->pdo))->apply($this->csv([
            'email' => ' JANE@Example.COM ',
            'first_name' => 'JANE',
            'last_name' => "o'brien",
            'course_code' => ' cs101',
            'role' => 'Teacher',
            'status' => 'Active',
        ]));

        self::assertSame(
            [['jane@example.com', 'Jane', "O'brien", 'CS101', 'teacher', 'active']],
            $this->pdo->query(
                'SELECT u.email, u.first_name, u.last_name, e.course_code, e.role, e.status
                 FROM enrolments e JOIN users u ON u.id = e.user_id',
            )->fetchAll(PDO::FETCH_NUM),
        );
    }

    public function testUpdatesChangedData(): void
    {
        $applier = new Applier($this->pdo);
        $applier->apply($this->csv([]));

        $result = $applier->apply($this->csv(['status' => 'suspended', 'source_updated_at' => '2026-02-11T08:00:00']));

        self::assertSame(1, $result->counts['update']);
        self::assertSame(
            ['suspended', '2026-02-10 19:00:00+00'],
            $this->pdo->query('SELECT status, source_updated_at FROM enrolments')->fetch(PDO::FETCH_NUM),
        );
    }

    public function testWritesTheNameOfTheRowThatWinsIt(): void
    {
        // A batch of one row: row 1 creates the user before the winning row 2 is written.
        (new Applier($this->pdo, batchSize: 1))->apply($this->csv(
            ['first_name' => 'Annie'],
            ['first_name' => 'Anna', 'course_code' => 'BIO150', 'source_updated_at' => '2026-02-11T08:00:00'],
            // Older than row 2, so its name doesn't count (D10).
            ['first_name' => 'Ann', 'course_code' => 'PHY210', 'source_updated_at' => '2026-02-09T08:00:00'],
        ));

        self::assertSame(
            [['Anna', '2026-02-10 19:00:00+00']],
            $this->pdo->query('SELECT first_name, source_updated_at FROM users')->fetchAll(PDO::FETCH_NUM),
        );
        self::assertSame(3, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testKeepsANewerStoredNameAgainstAnOlderFile(): void
    {
        $applier = new Applier($this->pdo);
        $applier->apply($this->csv(['source_updated_at' => '2026-02-12T08:00:00']));

        // A new enrolment, so the row is applied, but its name is older than the stored user's.
        $result = $applier->apply($this->csv(['first_name' => 'Anna', 'course_code' => 'BIO150']));

        self::assertSame(1, $result->counts['create']);
        self::assertSame('Ana', $this->pdo->query('SELECT first_name FROM users')->fetchColumn());
    }

    public function testStoresANewerTimestampOnTheUserWhenTheNameIsTheSame(): void
    {
        $applier = new Applier($this->pdo);
        $applier->apply($this->csv([]));

        $applier->apply($this->csv(['source_updated_at' => '2026-02-11T08:00:00']));

        // D26, applied to the user: a later file with a timestamp in between can't change the name.
        self::assertSame(
            '2026-02-10 19:00:00+00',
            $this->pdo->query('SELECT source_updated_at FROM users')->fetchColumn(),
        );
    }

    public function testReimportingTheSameFileChangesNothing(): void
    {
        $applier = new Applier($this->pdo);
        $applier->apply(self::SAMPLE);
        $before = $this->snapshot();

        $result = $applier->apply(self::SAMPLE);

        self::assertSame(
            ['create' => 0, 'update' => 0, 'unchanged' => 32, 'skip' => 2, 'conflict' => 2],
            $result->counts,
        );
        // updated_at is the time of the writing transaction, so any write would change it.
        self::assertSame($before, $this->snapshot());
    }

    public function testAnOlderFileDoesNotOverwriteNewerData(): void
    {
        $applier = new Applier($this->pdo);
        $applier->apply($this->csv(['status' => 'suspended', 'source_updated_at' => '2026-02-11T08:00:00']));
        $before = $this->snapshot();

        $result = $applier->apply($this->csv(['first_name' => 'Anna']));

        self::assertSame(1, $result->counts['skip']);
        self::assertSame($before, $this->snapshot());
    }

    public function testTheUpsertItselfNeverWritesOlderData(): void
    {
        $applier = new Applier($this->pdo);
        $applier->apply($this->csv(['source_updated_at' => '2026-02-11T08:00:00']));
        $before = $this->snapshot();

        // An out-of-date plan: an older row planned as an update. The SQL guard must still hold.
        $values = [...self::ROW, 'status' => 'suspended'];
        $row = Validator::validate(new CsvRecord(1, $values, array_values($values), null));
        $writer = new EnrolmentWriter($this->pdo, batchSize: 10);
        $writer->add(new PlannedRow($row, Action::Update, Reason::Ok, ['status'], winsName: true));
        $writer->flush();

        self::assertSame($before, $this->snapshot());
    }

    public function testAppliesWhenThePlanIsTheOnePreviewed(): void
    {
        $file = $this->csv([]);
        $previewHash = $this->preview($file);

        $result = (new Applier($this->pdo))->apply($file, $previewHash);

        self::assertSame(1, $result->counts['create']);
        self::assertSame($previewHash, $result->planHash);
    }

    public function testRefusesWhenThePlanChangedSinceThePreview(): void
    {
        $applier = new Applier($this->pdo);
        $file = $this->csv([]);
        $previewHash = $this->preview($file);
        // Another import stores the enrolment in the meantime, so row 1 is no longer a create.
        $applier->apply($this->csv(['status' => 'suspended']));
        $before = $this->snapshot();

        try {
            $applier->apply($file, $previewHash);
            self::fail('Expected the apply to be refused.');
        } catch (PlanChangedException $e) {
            self::assertStringContainsString('Preview the file again', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        self::assertFalse($this->pdo->inTransaction());
    }

    /**
     * Plans the file without writing, as a preview does.
     *
     * @return string the plan hash
     */
    private function preview(string $file): string
    {
        return (new DiffPlanner($this->pdo))->plan($file, new class implements PlanSink {
            public function add(PlannedRow $row): void
            {
            }
        });
    }

    /**
     * Every stored column of every user and enrolment, timestamps included.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        return [
            'users' => $this->pdo->query('SELECT * FROM users ORDER BY id')->fetchAll(),
            'enrolments' => $this->pdo->query('SELECT * FROM enrolments ORDER BY id')->fetchAll(),
        ];
    }

    /**
     * Writes a CSV file with the brief's header and one data row per array of changed values.
     *
     * @param array<string, string> ...$rows
     */
    private function csv(array ...$rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'apply');
        $this->files[] = $path;
        $lines = [implode(',', array_keys(self::ROW))];
        foreach ($rows as $values) {
            $lines[] = implode(',', [...self::ROW, ...$values]);
        }
        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }
}
