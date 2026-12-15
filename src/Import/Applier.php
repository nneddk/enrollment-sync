<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvException;
use PDO;
use PDOException;
use Throwable;

/**
 * Applies an import: plans it and writes the result, in one transaction.
 */
final class Applier
{
    /**
     * The key of the PostgreSQL advisory lock that every import takes (D21). Any number works,
     * as long as every import uses the same one.
     */
    public const LOCK_KEY = 20271215;

    /**
     * @param int $batchSize how many rows are looked up, and written, at once
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $batchSize = 1000,
    ) {
    }

    /**
     * @param ?string $expectedPlanHash the plan hash of the preview the user saw, if any
     * @param ?PlanSink $output receives every planned row, in file order
     * @throws PlanChangedException if the plan differs from the preview's; nothing is written
     * @throws CsvException if the file can't be read or its header is unusable
     * @throws PDOException if the database fails; nothing is written
     */
    public function apply(string $path, ?string $expectedPlanHash = null, ?PlanSink $output = null): ApplyResult
    {
        $this->pdo->beginTransaction();
        try {
            // A second import waits here until the first commits or rolls back, which releases
            // the lock (D21). It then plans against the data the first one wrote.
            $this->pdo->prepare('SELECT pg_advisory_xact_lock(?)')->execute([self::LOCK_KEY]);

            // Each enrolment insert runs a foreign-key check on users. PostgreSQL caches that
            // check's plan, and if the statistics say users is small, the cached plan scans the
            // whole table, which this import keeps growing: a 200,000-row import took over eight
            // minutes instead of seconds. Planning each check for the table as it is avoids that.
            $this->pdo->exec('SET LOCAL plan_cache_mode = force_custom_plan');

            $writer = new EnrolmentWriter($this->pdo, $this->batchSize, $output);
            $planHash = (new DiffPlanner($this->pdo, $this->batchSize))->plan($path, $writer);
            $writer->flush();

            // The plan is made again under the lock. If the file or the database has changed it
            // since the preview, the user hasn't seen what would happen, so everything written
            // is rolled back (D20).
            if ($expectedPlanHash !== null && $planHash !== $expectedPlanHash) {
                throw new PlanChangedException(
                    'The import has changed since it was previewed. Preview the file again before applying it.',
                );
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return new ApplyResult($writer->counts(), $planHash);
    }
}
