<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use InvalidArgumentException;

/**
 * The command line is wrong: an unknown option, a missing value. bin/sync exits 2 on it.
 *
 * It isn't a RuntimeException, so it can't be mistaken for a failure while running (exit 1).
 */
final class UsageException extends InvalidArgumentException
{
}
