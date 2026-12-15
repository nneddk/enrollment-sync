<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Import\PlannedRow;

/**
 * Streams exactly {"rows":[{"line":1,"action":"create","reason":"ok"},...]}: no other keys, no
 * spaces, no line breaks, nothing else on stdout. Each row is written as soon as it is planned,
 * so the output never has to be held in memory.
 */
final class JsonOutput implements Output
{
    private bool $started = false;

    /**
     * @param resource $stdout
     */
    public function __construct(
        private $stdout,
    ) {
    }

    public function add(PlannedRow $row): void
    {
        // The opening is written with the first row, so an error before any row (a bad header,
        // a missing schema) leaves stdout empty instead of half a JSON document.
        fwrite($this->stdout, ($this->started ? ',' : '{"rows":[') . json_encode([
            'line' => $row->row->line,
            'action' => $row->action->value,
            'reason' => $row->reason->value,
        ], JSON_THROW_ON_ERROR));
        $this->started = true;
    }

    public function finish(): void
    {
        fwrite($this->stdout, ($this->started ? '' : '{"rows":[') . ']}');
    }
}
