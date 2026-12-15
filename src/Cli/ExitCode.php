<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

/**
 * Process exit codes for bin/sync.
 */
enum ExitCode: int
{
    /** The command finished. An import with rejected rows still counts as success. */
    case Success = 0;

    /** Something failed while running: missing config, database error, unreadable file. */
    case RuntimeError = 1;

    /** The command line itself is wrong: unknown command, missing or extra arguments. */
    case BadArguments = 2;
}
