<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A CSV record after normalising and validation.
 */
final readonly class ValidatedRow
{
    /**
     * @param int $line the data record number: 1-based, header excluded (D16)
     * @param list<Problem> $problems every problem with the row, in the brief's order (D7);
     *                                empty if the row is valid
     */
    public function __construct(
        public int $line,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public string $status,
        public array $problems,
    ) {
    }

    /**
     * A row with any problem is skipped, and takes no part in the later checks (D2).
     */
    public function isValid(): bool
    {
        return $this->problems === [];
    }
}
