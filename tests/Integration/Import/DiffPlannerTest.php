<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Import;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\DiffPlanner;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\PlanSink;
use PDO;
use PHPUnit\Framework\TestCase;

final class DiffPlannerTest extends TestCase
{
    private const SAMPLE = __DIR__ . '/../../../sample/enrolments_sample.csv';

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
            'ana@example.com,Ana,Lee,CS101,student,2026-03-02,2026-11-02,active,2026-02-10T08:00:00',
            'ana@example.com,Anna,Lee,BIO150,student,2026-03-02,2026-11-02,active,2026-02-11T08:00:00',
        ));

        self::assertFalse($rows[1]->winsName);
        self::assertTrue($rows[2]->winsName);
    }

    /**
     * @return array<int, PlannedRow> keyed by line
     */
    private function plan(string $path): array
    {
        $sink = new class implements PlanSink {
            /** @var array<int, PlannedRow> */
            public array $rows = [];

            public function add(PlannedRow $row): void
            {
                $this->rows[$row->row->line] = $row;
            }
        };
        (new DiffPlanner($this->pdo))->plan($path, $sink);

        return $sink->rows;
    }

    /**
     * Writes a CSV file with the brief's header and the given data rows.
     */
    private function csv(string ...$rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'plan');
        $this->files[] = $path;
        file_put_contents(
            $path,
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . implode("\n", $rows) . "\n",
        );

        return $path;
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
