<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * What the import will do with one row.
 */
final readonly class PlannedRow
{
    /**
     * @param bool $winsName whether the user's name comes from this row (D10); never true for a
     *                       row that is skipped or in conflict
     */
    public function __construct(
        public ValidatedRow $row,
        public Action $action,
        public Reason $reason,
        public bool $winsName = false,
    ) {
    }
}
