<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Import\PlanSink;

/**
 * Writes an import's rows to stdout as they are planned, in one of the --format choices.
 */
interface Output extends PlanSink
{
    /**
     * Writes whatever comes after the last row.
     */
    public function finish(): void;
}
