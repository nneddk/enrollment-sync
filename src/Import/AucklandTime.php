<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Converts the file's dates and times, which are Pacific/Auckland local time without an
 * offset, to UTC (D8).
 */
final class AucklandTime
{
    /**
     * YYYY-MM-DD, optionally followed by T or a space and HH:MM, HH:MM:SS or HH:MM:SS.fraction.
     * Nothing may come after it, so a value with an offset or Z doesn't match (D8).
     * Without the u flag, \d matches only the ASCII digits 0-9.
     */
    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d+))?)?)?$/';

    /** The local time, written out in full, as PHP's date functions read and write it. */
    private const WALL_CLOCK = 'Y-m-d H:i:s.u';

    /**
     * @return ?DateTimeImmutable the moment in UTC, or null if the value isn't a valid
     *                            Pacific/Auckland date and time (reported as bad_date)
     */
    public static function toUtc(string $value): ?DateTimeImmutable
    {
        $wallClock = self::wallClock($value);
        if ($wallClock === null) {
            return null;
        }

        $zone = new DateTimeZone('Pacific/Auckland');
        $local = DateTimeImmutable::createFromFormat('!' . self::WALL_CLOCK, $wallClock, $zone);

        // When daylight saving starts, the clocks skip from 02:00 to 03:00, so 02:30 never
        // happens. PHP doesn't reject such a time: it moves it an hour later. Converting back
        // to local time shows the move, and the value is bad_date (D5a).
        if ($local->format(self::WALL_CLOCK) !== $wallClock) {
            return null;
        }

        // When daylight saving ends, the clocks go back from 03:00 to 02:00, so 02:30 happens
        // twice, an hour apart. PHP picks the second time; the first is used instead (D5b).
        // New Zealand's clocks always change by one hour, so if the moment an hour earlier
        // shows the same local time, that moment is the first occurrence.
        $utc = $local->setTimezone(new DateTimeZone('UTC'));
        $hourEarlier = $utc->sub(new DateInterval('PT1H'));
        if ($hourEarlier->setTimezone($zone)->format(self::WALL_CLOCK) === $wallClock) {
            return $hourEarlier;
        }

        return $utc;
    }

    /**
     * Checks the format and the calendar, and fills in what was left out: a date alone means
     * midnight (D8). Surrounding spaces are ignored.
     *
     * @return ?string the local time as 'Y-m-d H:i:s.u', or null if the value isn't valid
     */
    private static function wallClock(string $value): ?string
    {
        // PREG_UNMATCHED_AS_NULL: a part that was left out, such as the seconds, is null.
        if (preg_match(self::PATTERN, trim($value), $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        [, $year, $month, $day] = $parts;
        $hour = $parts[4] ?? '00';
        $minute = $parts[5] ?? '00';
        $second = $parts[6] ?? '00';
        // PHP keeps microseconds, the same precision as PostgreSQL's TIMESTAMPTZ. Further digits
        // are dropped.
        $microsecond = substr(str_pad($parts[7] ?? '', 6, '0'), 0, 6);

        // checkdate() rejects dates that aren't in the calendar, such as February 30.
        if (
            !checkdate((int) $month, (int) $day, (int) $year)
            || (int) $hour > 23
            || (int) $minute > 59
            || (int) $second > 59
        ) {
            return null;
        }

        return "{$year}-{$month}-{$day} {$hour}:{$minute}:{$second}.{$microsecond}";
    }
}
