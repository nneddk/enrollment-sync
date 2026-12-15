<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * One thing wrong with a row: the reason code, and a message saying exactly what is wrong.
 */
final readonly class Problem
{
    public function __construct(
        public Reason $reason,
        public string $message,
    ) {
    }
}
