<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * What an import did.
 */
final readonly class ApplyResult
{
    /**
     * @param array<string, int> $counts the number of rows per action, keyed by the action's
     *                                   value; every action is present, with 0 if no row had it
     * @param string $planHash the hash of the plan that was applied (D20)
     */
    public function __construct(
        public array $counts,
        public string $planHash,
    ) {
    }
}
