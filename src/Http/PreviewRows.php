<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use DateTimeImmutable;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\PlanSink;
use EnrolmentSync\Import\Problem;
use EnrolmentSync\Import\Reason;
use Generator;

/**
 * A preview's planned rows, one JSON object per line, in file order: written while the file is
 * planned, then read back a row at a time, so a large file is never held in memory.
 */
final class PreviewRows implements PlanSink
{
    /** @var resource */
    private $handle;

    /** @var array<string, int> rows per action, keyed by the action's value */
    public array $actions;

    /** @var array<string, int> rows per reason, keyed by the reason's value */
    public array $reasons;

    public function __construct(string $path)
    {
        $this->handle = fopen($path, 'xb');
        $this->actions = array_fill_keys(array_map(fn (Action $a) => $a->value, Action::cases()), 0);
        $this->reasons = array_fill_keys(array_map(fn (Reason $r) => $r->value, Reason::cases()), 0);
    }

    public function add(PlannedRow $planned): void
    {
        $this->actions[$planned->action->value]++;
        $this->reasons[$planned->reason->value]++;
        $row = $planned->row;
        $utc = static fn (?DateTimeImmutable $time): ?string => $time?->format('Y-m-d\TH:i:sp');
        fwrite($this->handle, json_encode([
            'line' => $row->line,
            'action' => $planned->action->value,
            'reason' => $planned->reason->value,
            // Every problem with a row that failed validation, in the brief's order (D7).
            'problems' => array_map(fn (Problem $p) => $p->message, $row->problems),
            'changedFields' => $planned->changedFields,
            // The values after normalising. Dates are in UTC, or null if they couldn't be read.
            'email' => $row->email,
            'firstName' => $row->firstName,
            'lastName' => $row->lastName,
            'courseCode' => $row->courseCode,
            'role' => $row->role,
            'status' => $row->status,
            'startsAt' => $utc($row->startsAt),
            'endsAt' => $utc($row->endsAt),
            'sourceUpdatedAt' => $utc($row->sourceUpdatedAt),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    public function close(): void
    {
        fclose($this->handle);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public static function read(string $path): Generator
    {
        $handle = fopen($path, 'rb');
        try {
            while (($line = fgets($handle)) !== false) {
                yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($handle);
        }
    }
}
