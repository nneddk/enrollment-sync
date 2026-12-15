<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use PDO;

/**
 * The Applier's sink: writes the planned creates and updates in batches, users first, then
 * enrolments, and counts every row by action.
 *
 * Each upsert only overwrites stored data that is not newer, and only if something differs, so
 * re-importing a file writes nothing and an older row can never win.
 */
final class EnrolmentWriter implements PlanSink
{
    /** @var array<string, int> */
    private array $counts;

    /** @var list<PlannedRow> creates and updates not yet written */
    private array $batch = [];

    /**
     * @param ?PlanSink $output receives every row too, such as the CLI's output
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $batchSize,
        private readonly ?PlanSink $output = null,
    ) {
        $actions = array_map(static fn (Action $action): string => $action->value, Action::cases());
        $this->counts = array_fill_keys($actions, 0);
    }

    public function add(PlannedRow $row): void
    {
        $this->counts[$row->action->value]++;
        // ?-> calls add() only if there is an output.
        $this->output?->add($row);
        if ($row->action !== Action::Create && $row->action !== Action::Update) {
            return;
        }
        $this->batch[] = $row;
        if (count($this->batch) === $this->batchSize) {
            $this->flush();
        }
    }

    /**
     * Writes the rows still waiting. Call it once the plan is finished.
     */
    public function flush(): void
    {
        if ($this->batch === []) {
            return;
        }
        $this->writeNames();
        $this->insertMissingUsers();
        $this->upsertEnrolments();
        $this->batch = [];
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        return $this->counts;
    }

    /**
     * The rows that win their user's name write it, with their timestamp, unless the stored user
     * is newer (D10). A newer timestamp is stored even if the name is the same (D26).
     */
    private function writeNames(): void
    {
        $rows = array_filter($this->batch, static fn (PlannedRow $planned): bool => $planned->winsName);
        $this->insertUsers($rows, <<<'SQL'
            ON CONFLICT (email) DO UPDATE SET
                first_name = excluded.first_name,
                last_name = excluded.last_name,
                source_updated_at = excluded.source_updated_at,
                updated_at = now()
            WHERE users.source_updated_at <= excluded.source_updated_at
              AND (users.first_name, users.last_name, users.source_updated_at)
                  IS DISTINCT FROM (excluded.first_name, excluded.last_name, excluded.source_updated_at)
            SQL);
    }

    /**
     * An enrolment needs its user to exist. A new user whose name-winning row comes later gets
     * this row's name for now; the winning row overwrites it, since it is never older.
     */
    private function insertMissingUsers(): void
    {
        $rows = [];
        foreach ($this->batch as $planned) {
            if ($planned->action === Action::Create && !$planned->winsName) {
                $rows[$planned->row->email] ??= $planned;
            }
        }
        $this->insertUsers($rows, 'ON CONFLICT (email) DO NOTHING');
    }

    /**
     * @param array<PlannedRow> $rows
     */
    private function insertUsers(array $rows, string $onConflict): void
    {
        if ($rows === []) {
            return;
        }
        $values = implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?)'));
        $parameters = [];
        foreach ($rows as $planned) {
            $row = $planned->row;
            array_push($parameters, $row->email, $row->firstName, $row->lastName, self::utc($row->sourceUpdatedAt));
        }
        $this->pdo->prepare(
            "INSERT INTO users (email, first_name, last_name, source_updated_at) VALUES {$values} {$onConflict}",
        )->execute($parameters);
    }

    /**
     * Inserts new enrolments and updates changed ones. The WHERE clause is the never-older rule
     * in SQL: even if the plan were out of date, older data can't overwrite newer (D17).
     */
    private function upsertEnrolments(): void
    {
        $values = implode(', ', array_fill(0, count($this->batch), '(?, ?, ?, ?, ?, ?, ?)'));
        $parameters = [];
        foreach ($this->batch as $planned) {
            $row = $planned->row;
            array_push(
                $parameters,
                $row->email,
                $row->courseCode,
                $row->role,
                self::utc($row->startsAt),
                self::utc($row->endsAt),
                $row->status,
                self::utc($row->sourceUpdatedAt),
            );
        }

        // The VALUES list holds emails; the join turns each into its user's id.
        $this->pdo->prepare(<<<SQL
            INSERT INTO enrolments (user_id, course_code, role, starts_at, ends_at, status, source_updated_at)
            SELECT u.id, v.course_code, v.role, v.starts_at::timestamptz, v.ends_at::timestamptz, v.status,
                   v.source_updated_at::timestamptz
            FROM (VALUES {$values}) AS v (email, course_code, role, starts_at, ends_at, status, source_updated_at)
            JOIN users u ON u.email = v.email
            ON CONFLICT (user_id, course_code) DO UPDATE SET
                role = excluded.role,
                starts_at = excluded.starts_at,
                ends_at = excluded.ends_at,
                status = excluded.status,
                source_updated_at = excluded.source_updated_at,
                updated_at = now()
            WHERE enrolments.source_updated_at <= excluded.source_updated_at
              AND (enrolments.role, enrolments.starts_at, enrolments.ends_at, enrolments.status,
                   enrolments.source_updated_at)
                  IS DISTINCT FROM (excluded.role, excluded.starts_at, excluded.ends_at, excluded.status,
                   excluded.source_updated_at)
            SQL)->execute($parameters);
    }

    private static function utc(DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d H:i:s.uP');
    }
}
