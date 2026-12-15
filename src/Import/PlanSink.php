<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Receives each planned row as soon as it is decided, in file order. The CLI, the HTTP API and
 * the Applier each pass their own, so no list of 200,000 rows is ever built.
 */
interface PlanSink
{
    public function add(PlannedRow $row): void;
}
