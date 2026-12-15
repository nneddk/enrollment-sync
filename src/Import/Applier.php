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
     * @throws CsvException if the file can't be read or its header is unusable
     * @throws PDOException if the database fails; nothing is written
     */
    public function apply(string $path): ApplyResult
    {
        $this->pdo->beginTransaction();
        try {
            // A second import waits here until the first commits or rolls back, which releases
            // the lock (D21). It then plans against the data the first one wrote.
            $this->pdo->prepare('SELECT pg_advisory_xact_lock(?)')->execute([self::LOCK_KEY]);

            $writer = new EnrolmentWriter($this->pdo, $this->batchSize);
            $planHash = (new DiffPlanner($this->pdo, $this->batchSize))->plan($path, $writer);
            $writer->flush();
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return new ApplyResult($writer->counts(), $planHash);
    }
}
