<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Csv\CsvReader;
use Generator;
use HashContext;
use PDO;
use PDOException;

/**
 * Plans an import: decides every row's action and reason, writing nothing.
 *
 * Pass 1 runs the in-file checks over the whole file. Pass 2 reads the file again and compares
 * each row that passed them with the database, sending every row to a sink as soon as it is
 * decided.
 */
final class DiffPlanner
{
    /**
     * @param int $batchSize how many rows are compared with the database at once (D13)
     * @param bool $tablesExist false to compare the file with an empty database, for a dry run
     *                          before create-schema (D22)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $batchSize = 1000,
        private readonly bool $tablesExist = true,
    ) {
    }

    /**
     * Plans the file inside a READ ONLY transaction, then rolls it back: for a dry run or a
     * preview, which must write nothing. PostgreSQL itself refuses any write, whatever the code
     * does.
     *
     * @return string the plan hash, as plan() returns it
     * @throws CsvException if the file can't be read or its header is unusable
     * @throws PDOException if the database can't be read
     */
    public function planReadOnly(string $path, PlanSink $sink): string
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('SET TRANSACTION READ ONLY');

            return $this->plan($path, $sink);
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * @return string the plan hash: SHA-256 of the file's own hash and every row's line, action
     *                and reason. Apply plans again and compares it, so it refuses if the file or
     *                the database changed the plan since the preview (D20).
     * @throws CsvException if the file can't be read or its header is unusable
     * @throws PDOException if the database can't be read
     */
    public function plan(string $path, PlanSink $sink): string
    {
        $reader = CsvReader::open($path);
        $classifier = InFileClassifier::scan(self::validatedRows($reader));

        $hash = hash_init('sha256');
        hash_update($hash, hash_file('sha256', $path));

        // One query per batch instead of one per row, while only a batch of rows is in memory.
        $batch = [];
        foreach (self::validatedRows($reader) as $row) {
            $batch[] = $row;
            if (count($batch) === $this->batchSize) {
                $this->planBatch($batch, $classifier, $sink, $hash);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->planBatch($batch, $classifier, $sink, $hash);
        }

        return hash_final($hash);
    }

    /**
     * @param list<ValidatedRow> $batch
     */
    private function planBatch(array $batch, InFileClassifier $classifier, PlanSink $sink, HashContext $hash): void
    {
        $passed = array_filter(
            $batch,
            static fn (ValidatedRow $row): bool => $classifier->outcome($row->line)->passed(),
        );
        $enrolments = $this->storedEnrolments($passed);
        $users = $this->storedUsers(array_filter(
            $passed,
            static fn (ValidatedRow $row): bool => $classifier->outcome($row->line) === InFileOutcome::WinsName,
        ));

        foreach ($batch as $row) {
            $outcome = $classifier->outcome($row->line);
            // The batch can hold other rows with the winner's email: only the winner gets the user.
            $winsName = $outcome === InFileOutcome::WinsName;
            $planned = $outcome->passed()
                ? self::compare(
                    $row,
                    $winsName,
                    $enrolments["{$row->email}\0{$row->courseCode}"] ?? null,
                    $winsName ? ($users[$row->email] ?? null) : null,
                )
                : self::classify($row, $outcome);

            hash_update($hash, "{$row->line} {$planned->action->value} {$planned->reason->value}\n");
            $sink->add($planned);
        }
    }

    /**
     * A row that didn't pass the in-file checks: its action and reason follow from the outcome.
     */
    private static function classify(ValidatedRow $row, InFileOutcome $outcome): PlannedRow
    {
        return match ($outcome) {
            // The JSON output shows a row's first problem (D7).
            InFileOutcome::Invalid => new PlannedRow($row, Action::Skip, $row->problems[0]->reason),
            InFileOutcome::StaleSource => new PlannedRow($row, Action::Skip, Reason::StaleSource),
            InFileOutcome::DuplicateInFile => new PlannedRow($row, Action::Skip, Reason::DuplicateInFile),
            InFileOutcome::RoleConflict => new PlannedRow($row, Action::Conflict, Reason::RoleConflictInFile),
        };
    }

    /**
     * A row that passed the in-file checks, compared with the stored enrolment for its email and
     * course (D13, D17), and with the stored user if the row wins the name (D10).
     *
     * @param bool $winsName whether the row wins its user's name in the file (D10)
     * @param ?array<string, string> $enrolment null if there is none
     * @param ?array<string, string> $user null if there is none, or the row doesn't win the name
     */
    private static function compare(ValidatedRow $row, bool $winsName, ?array $enrolment, ?array $user): PlannedRow
    {
        if ($enrolment === null) {
            return new PlannedRow($row, Action::Create, Reason::Ok, winsName: $winsName);
        }

        // DateTimeImmutable objects compare as moments in time, so < and != work on them.
        $storedUpdatedAt = new DateTimeImmutable($enrolment['source_updated_at']);
        if ($row->sourceUpdatedAt < $storedUpdatedAt) {
            return new PlannedRow($row, Action::Skip, Reason::StaleSource);
        }

        // An equal timestamp with different data is an update (D17).
        $changed = [];
        // Only the row that wins the name can change it, and only if it isn't older than the
        // stored user (D10). Other rows' names are ignored.
        if ($user !== null && $row->sourceUpdatedAt >= new DateTimeImmutable($user['source_updated_at'])) {
            if ($row->firstName !== $user['first_name']) {
                $changed[] = 'first_name';
            }
            if ($row->lastName !== $user['last_name']) {
                $changed[] = 'last_name';
            }
        }
        if ($row->role !== $enrolment['role']) {
            $changed[] = 'role';
        }
        if ($row->startsAt != new DateTimeImmutable($enrolment['starts_at'])) {
            $changed[] = 'starts_at';
        }
        if ($row->endsAt != new DateTimeImmutable($enrolment['ends_at'])) {
            $changed[] = 'ends_at';
        }
        if ($row->status !== $enrolment['status']) {
            $changed[] = 'status';
        }
        // A newer timestamp is stored even when nothing else differs, so that a later file with
        // a timestamp in between can't overwrite this data (D26).
        if ($row->sourceUpdatedAt > $storedUpdatedAt) {
            $changed[] = 'source_updated_at';
        }

        if ($changed === []) {
            return new PlannedRow($row, Action::Unchanged, Reason::Ok, winsName: $winsName);
        }

        return new PlannedRow($row, Action::Update, Reason::Ok, $changed, $winsName);
    }

    /**
     * The stored users with these rows' emails, in one query.
     *
     * @param array<ValidatedRow> $rows
     * @return array<string, array<string, string>> keyed by email
     */
    private function storedUsers(array $rows): array
    {
        if ($rows === [] || !$this->tablesExist) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($rows), '?'));
        $statement = $this->pdo->prepare(
            "SELECT email, first_name, last_name, source_updated_at FROM users WHERE email IN ({$placeholders})",
        );
        $statement->execute(array_values(array_map(static fn (ValidatedRow $row): string => $row->email, $rows)));

        // array_column() with null keeps whole rows, keyed by their email.
        return array_column($statement->fetchAll(), null, 'email');
    }

    /**
     * The stored enrolments for these rows' email and course pairs, in one query.
     *
     * @param array<ValidatedRow> $rows
     * @return array<string, array<string, string>> keyed by "email\0course"
     */
    private function storedEnrolments(array $rows): array
    {
        if ($rows === [] || !$this->tablesExist) {
            return [];
        }

        // One "(?, ?)" per row: a batch of 1,000 rows uses 2,000 of PostgreSQL's 65,535 parameters.
        // The pairs are joined as a table. A "(email, course_code) IN (...)" list would be one OR
        // term per pair, tested on every stored row whenever the statistics make the tables look
        // small, as they do when they're analysed while an import is still writing.
        $pairs = implode(', ', array_fill(0, count($rows), '(?, ?)'));
        $statement = $this->pdo->prepare(
            "SELECT u.email, e.course_code, e.role, e.starts_at, e.ends_at, e.status, e.source_updated_at
             FROM (VALUES {$pairs}) AS v (email, course_code)
             JOIN users u ON u.email = v.email
             JOIN enrolments e ON e.user_id = u.id AND e.course_code = v.course_code",
        );
        $parameters = [];
        foreach ($rows as $row) {
            $parameters[] = $row->email;
            $parameters[] = $row->courseCode;
        }
        $statement->execute($parameters);

        $stored = [];
        foreach ($statement as $enrolment) {
            $stored["{$enrolment['email']}\0{$enrolment['course_code']}"] = $enrolment;
        }

        return $stored;
    }

    /**
     * Each pass reads the file from the start, one record at a time.
     *
     * @return Generator<int, ValidatedRow>
     */
    private static function validatedRows(CsvReader $reader): Generator
    {
        foreach ($reader->records() as $record) {
            yield Validator::validate($record);
        }
    }
}
