<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

/**
 * Pass 1: the checks that compare the rows of one file with each other (D4). No database access.
 *
 * A later row can turn an earlier one into a role conflict, so the whole file is scanned before
 * the outcomes are read. Only small maps are kept, never the rows themselves, so memory stays
 * low on a large file.
 */
final class InFileClassifier
{
    /** Fills $outcomes at lines that yielded no row, such as blank lines. */
    private const NO_ROW = ' ';

    /**
     * When each key first appeared: its source_updated_at in microseconds since 1970, keyed by
     * "email\0course\0role" (D4). "\0" can't be part of an email or a role, so it keeps the
     * parts apart.
     *
     * @var array<string, int>
     */
    private array $firstTimestamps = [];

    /**
     * Each email and course group's first line, keyed by "email\0course", or 0 once a second
     * role has shown up in the group.
     *
     * @var array<string, int>
     */
    private array $groups = [];

    /** One byte per line: the InFileOutcome value of line N is the byte at offset N. */
    private string $outcomes = '';

    private function __construct()
    {
    }

    /**
     * Runs pass 1 over the rows of a file, in file order.
     *
     * @param iterable<ValidatedRow> $rows
     */
    public static function scan(iterable $rows): self
    {
        $classifier = new self();
        foreach ($rows as $row) {
            $classifier->add($row);
        }
        $classifier->pickNameWinners();

        return $classifier;
    }

    public function outcome(int $line): InFileOutcome
    {
        return InFileOutcome::from($this->outcomes[$line]);
    }

    private function add(ValidatedRow $row): void
    {
        if (!$row->isValid()) {
            $this->record($row->line, InFileOutcome::Invalid);

            return;
        }

        $group = "{$row->email}\0{$row->courseCode}";
        $key = "{$group}\0{$row->role}";
        $timestamp = self::microseconds($row->sourceUpdatedAt);

        // A repeated key is compared with the key's first occurrence, not its latest one (D4).
        // An equal timestamp is a duplicate (D6), and so is a newer one (D3).
        $firstTimestamp = $this->firstTimestamps[$key] ?? null;
        if ($firstTimestamp !== null) {
            $outcome = $timestamp < $firstTimestamp ? InFileOutcome::StaleSource : InFileOutcome::DuplicateInFile;
            $this->record($row->line, $outcome);

            return;
        }

        $this->firstTimestamps[$key] = $timestamp;

        $groupFirstLine = $this->groups[$group] ?? null;
        if ($groupFirstLine === null) {
            $this->groups[$group] = $row->line;
            $this->record($row->line, InFileOutcome::Passed);

            return;
        }

        // A new key in a group seen before is a second role for the same email and course. Every
        // first occurrence in the group is a conflict, the earlier one included (D4). Until now
        // the group had a single key, so its first line is the only earlier row to change.
        if ($groupFirstLine !== 0) {
            $this->outcomes[$groupFirstLine] = InFileOutcome::RoleConflict->value;
            $this->groups[$group] = 0;
        }
        $this->record($row->line, InFileOutcome::RoleConflict);
    }

    /**
     * One person per email: the name comes from the newest row that passed the in-file checks,
     * and on a tie from the first of them (D10). A skipped or conflicting row never sets a name.
     *
     * Each passed row is the first occurrence of its key, in a group with a single key. Sorting
     * the keys puts each email's keys next to each other, so the winner of each email is found
     * in one loop, without another map keyed by email.
     */
    private function pickNameWinners(): void
    {
        // SORT_STRING compares the keys byte by byte. Every key starts with "email\0", so the
        // keys of one email can't be split up by another email's.
        ksort($this->firstTimestamps, SORT_STRING);

        $email = null;
        $winnerLine = 0;
        $winnerTimestamp = 0;
        foreach ($this->firstTimestamps as $key => $timestamp) {
            // The group is everything before the last "\0", the email everything before the first.
            $line = $this->groups[substr($key, 0, strrpos($key, "\0"))];
            if ($line === 0) {
                continue; // a role conflict
            }
            $keyEmail = substr($key, 0, strpos($key, "\0"));
            if ($keyEmail !== $email) {
                $this->markNameWinner($winnerLine);
                $email = $keyEmail;
                $winnerLine = $line;
                $winnerTimestamp = $timestamp;
            } elseif ($timestamp > $winnerTimestamp || ($timestamp === $winnerTimestamp && $line < $winnerLine)) {
                $winnerLine = $line;
                $winnerTimestamp = $timestamp;
            }
        }
        $this->markNameWinner($winnerLine);

        // Only the outcomes are needed from here on, so the maps' memory is given back.
        $this->firstTimestamps = [];
        $this->groups = [];
    }

    private function markNameWinner(int $line): void
    {
        if ($line !== 0) {
            $this->outcomes[$line] = InFileOutcome::WinsName->value;
        }
    }

    private function record(int $line, InFileOutcome $outcome): void
    {
        // Lines count from 1 and a blank line yields no row, so the string is padded up to the
        // line first. .= appends to the string in place.
        $this->outcomes .= str_repeat(self::NO_ROW, $line - strlen($this->outcomes)) . $outcome->value;
    }

    /**
     * An int takes far less memory than a DateTimeImmutable, and still compares to the microsecond.
     */
    private static function microseconds(DateTimeImmutable $time): int
    {
        return $time->getTimestamp() * 1_000_000 + (int) $time->format('u');
    }
}
