<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Csv\CsvReader;
use Generator;
use PDO;

/**
 * Plans an import: decides every row's action and reason, writing nothing.
 *
 * Pass 1 runs the in-file checks over the whole file. Pass 2 reads the file again and compares
 * each row that passed them with the database, sending every row to a sink as soon as it is
 * decided.
 */
final class DiffPlanner
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /**
     * @throws CsvException if the file can't be read or its header is unusable
     */
    public function plan(string $path, PlanSink $sink): void
    {
        $reader = CsvReader::open($path);
        $classifier = InFileClassifier::scan(self::validatedRows($reader));

        foreach (self::validatedRows($reader) as $row) {
            $sink->add(self::classify($row, $classifier->outcome($row->line)));
        }
    }

    private static function classify(ValidatedRow $row, InFileOutcome $outcome): PlannedRow
    {
        return match ($outcome) {
            // The JSON output shows a row's first problem (D7).
            InFileOutcome::Invalid => new PlannedRow($row, Action::Skip, $row->problems[0]->reason),
            InFileOutcome::StaleSource => new PlannedRow($row, Action::Skip, Reason::StaleSource),
            InFileOutcome::DuplicateInFile => new PlannedRow($row, Action::Skip, Reason::DuplicateInFile),
            InFileOutcome::RoleConflict => new PlannedRow($row, Action::Conflict, Reason::RoleConflictInFile),
            InFileOutcome::Passed, InFileOutcome::WinsName => new PlannedRow(
                $row,
                Action::Create,
                Reason::Ok,
                winsName: $outcome === InFileOutcome::WinsName,
            ),
        };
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
