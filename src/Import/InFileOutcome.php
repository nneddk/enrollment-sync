<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * What the in-file checks decided about one row (D4). Each value is a single byte, so the
 * classifier can keep one outcome per line in a string.
 */
enum InFileOutcome: string
{
    /** Failed validation, so it takes no part in the in-file checks (D2). */
    case Invalid = 'i';

    /** The first row with its email, course and role: it goes on to the database checks. */
    case Passed = 'p';

    /** Passed, and the newest such row for its email, so the user's name comes from it (D10). */
    case WinsName = 'w';

    /** The same email, course and role as an earlier row, but older: skip / stale_source. */
    case StaleSource = 's';

    /** The same email, course and role as an earlier row, and not older: skip / duplicate_in_file. */
    case DuplicateInFile = 'd';

    /** The first row with its role, in an email and course that has more than one: conflict / role_conflict_in_file. */
    case RoleConflict = 'c';

    /**
     * Whether the row passed the in-file checks and goes on to the database checks.
     */
    public function passed(): bool
    {
        return $this === self::Passed || $this === self::WinsName;
    }
}
