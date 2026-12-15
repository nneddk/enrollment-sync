<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Problem;

/**
 * A summary for people: one line for each row that needs a look (skips, conflicts and updates),
 * then the count of each action. Creates and unchanged rows are only counted.
 */
final class TextOutput implements Output
{
    /** @var array<string, int> rows per action, keyed by the action's value */
    private array $counts;

    private bool $printedRows = false;

    /**
     * @param resource $stdout
     */
    public function __construct(
        private $stdout,
        private bool $dryRun,
    ) {
        $this->counts = array_fill_keys(array_map(fn (Action $a) => $a->value, Action::cases()), 0);
    }

    public function add(PlannedRow $row): void
    {
        $this->counts[$row->action->value]++;
        $details = match ($row->action) {
            Action::Skip, Action::Conflict => implode('; ', array_map(
                fn (Problem $p) => $p->message,
                $row->row->problems,
            )),
            Action::Update => 'changed: ' . implode(', ', $row->changedFields),
            Action::Create, Action::Unchanged => null,
        };
        if ($details === null) {
            return;
        }
        fwrite($this->stdout, sprintf(
            "Line %d: %s %s%s\n",
            $row->row->line,
            $row->action->value,
            $row->reason->value,
            $details === '' ? '' : " - {$details}",
        ));
        $this->printedRows = true;
    }

    public function finish(): void
    {
        $counts = [];
        foreach ($this->counts as $action => $count) {
            $counts[] = "{$action}: {$count}";
        }
        $counts[] = 'total: ' . array_sum($this->counts);
        fwrite($this->stdout, ($this->printedRows ? "\n" : '')
            . ($this->dryRun ? "Dry run: nothing was written.\n" : "Import finished.\n")
            . implode(', ', $counts) . "\n");
    }
}
