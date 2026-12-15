<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use EnrolmentSync\Import\AucklandTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AucklandTimeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function localTimes(): array
    {
        return [
            // The sample file's first data row. March is daylight saving time (NZDT, +13:00).
            'daylight saving time' => ['2026-03-11T09:00:00', '2026-03-10T20:00:00.000000Z'],
            'daylight saving time in November' => ['2026-11-11T17:00:00', '2026-11-11T04:00:00.000000Z'],
            // July is standard time (NZST, +12:00).
            'standard time' => ['2026-07-01T12:00:00', '2026-07-01T00:00:00.000000Z'],
            'space instead of T' => ['2026-03-11 09:00:00', '2026-03-10T20:00:00.000000Z'],
            'no seconds' => ['2026-03-11T09:00', '2026-03-10T20:00:00.000000Z'],
            'date only means midnight' => ['2026-03-11', '2026-03-10T11:00:00.000000Z'],
            'fraction of a second' => ['2026-03-11T09:00:00.5', '2026-03-10T20:00:00.500000Z'],
            'digits past microseconds dropped' => ['2026-03-11T09:00:00.123456789', '2026-03-10T20:00:00.123456Z'],
            'leap day' => ['2028-02-29', '2028-02-28T11:00:00.000000Z'],
            'spaces around' => [' 2026-03-11T09:00:00 ', '2026-03-10T20:00:00.000000Z'],
        ];
    }

    #[DataProvider('localTimes')]
    public function testConvertsLocalTimeToUtc(string $local, string $expectedUtc): void
    {
        self::assertSame($expectedUtc, self::utc($local));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidValues(): array
    {
        return [
            // The brief's times have no offset (D8).
            'offset' => ['2026-03-11T09:00:00+13:00'],
            'Z for UTC' => ['2026-03-11T09:00:00Z'],
            'no such day' => ['2026-02-30'],
            'not a leap year' => ['2027-02-29'],
            'no such month' => ['2026-13-01'],
            'hour 24' => ['2026-03-11T24:00:00'],
            'minute 60' => ['2026-03-11T09:60'],
            'second 60' => ['2026-03-11T09:00:60'],
            'year 0' => ['0000-01-01'],
            'day first' => ['11/03/2026'],
            'single-digit month' => ['2026-3-11'],
            'single-digit hour' => ['2026-03-11T9:00'],
            'hour without minutes' => ['2026-03-11T09'],
            'T without a time' => ['2026-03-11T'],
            'dot without a fraction' => ['2026-03-11T09:00:00.'],
            'lower-case t' => ['2026-03-11t09:00:00'],
            'words' => ['yesterday'],
            'full-width digits' => ["\u{FF12}\u{FF10}\u{FF12}\u{FF16}-03-11"],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidValues')]
    public function testRejectsValuesThatAreNotAValidLocalTime(string $value): void
    {
        self::assertNull(AucklandTime::toUtc($value));
    }

    /**
     * Daylight saving started on 27 September 2026: at 02:00 NZST the clocks went to 03:00 NZDT.
     *
     * @return array<string, array{string}>
     */
    public static function skippedTimes(): array
    {
        return [
            'start of the gap' => ['2026-09-27T02:00:00'],
            'middle of the gap' => ['2026-09-27T02:30:00'],
            'end of the gap' => ['2026-09-27T02:59:59.999999'],
        ];
    }

    #[DataProvider('skippedTimes')]
    public function testRejectsTimesTheClocksSkip(string $value): void
    {
        self::assertNull(AucklandTime::toUtc($value));
    }

    public function testAcceptsTimesEitherSideOfTheGap(): void
    {
        self::assertSame('2026-09-26T13:59:59.000000Z', self::utc('2026-09-27T01:59:59'));
        self::assertSame('2026-09-26T14:00:00.000000Z', self::utc('2026-09-27T03:00:00'));
    }

    /**
     * Daylight saving ended on 5 April 2026: at 03:00 NZDT the clocks went back to 02:00 NZST,
     * so every time from 02:00 to 02:59:59 happened twice, an hour apart.
     *
     * @return array<string, array{string, string}>
     */
    public static function timesAroundTheRepeatedHour(): array
    {
        return [
            'just before the repeated hour' => ['2026-04-05T01:59:59', '2026-04-04T12:59:59.000000Z'],
            // The first occurrence (NZDT, +13:00) is used (D5b). The second would be 14:00Z.
            'start of the repeated hour' => ['2026-04-05T02:00:00', '2026-04-04T13:00:00.000000Z'],
            // The second occurrence would be 14:30Z.
            'middle of the repeated hour' => ['2026-04-05T02:30:00', '2026-04-04T13:30:00.000000Z'],
            'end of the repeated hour' => ['2026-04-05T02:59:59.999999', '2026-04-04T13:59:59.999999Z'],
            // 03:00 NZDT never showed, so 03:00 happened only once, in NZST.
            'just after the repeated hour' => ['2026-04-05T03:00:00', '2026-04-04T15:00:00.000000Z'],
        ];
    }

    #[DataProvider('timesAroundTheRepeatedHour')]
    public function testUsesTheFirstOccurrenceOfARepeatedTime(string $local, string $expectedUtc): void
    {
        self::assertSame($expectedUtc, self::utc($local));
    }

    public function testReturnsUtc(): void
    {
        self::assertSame('UTC', AucklandTime::toUtc('2026-03-11T09:00:00')->getTimezone()->getName());
    }

    private static function utc(string $local): ?string
    {
        return AucklandTime::toUtc($local)?->format('Y-m-d\TH:i:s.u\Z');
    }
}
