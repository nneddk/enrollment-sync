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

    /** The same email, course and role as an earlier row, but older: skip / stale_source. */
    case StaleSource = 's';

    /** The same email, course and role as an earlier row, and not older: skip / duplicate_in_file. */
    case DuplicateInFile = 'd';
}
