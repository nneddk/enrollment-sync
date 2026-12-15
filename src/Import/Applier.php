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
