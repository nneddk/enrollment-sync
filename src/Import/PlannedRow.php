<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * What the import will do with one row.
 */
final readonly class PlannedRow
{
    /**
     * @param list<string> $changedFields for an update, the stored columns it changes, in column
     *                                    order (D18); empty for every other action
     * @param bool $winsName whether the user's name comes from this row (D10); never true for a
     *                       row that is skipped or in conflict
     */
    public function __construct(
        public ValidatedRow $row,
        public Action $action,
        public Reason $reason,
        public array $changedFields = [],
        public bool $winsName = false,
    ) {
    }
}
