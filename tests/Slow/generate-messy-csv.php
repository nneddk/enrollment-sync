<?php

/**
 * Writes a large, messy enrolment CSV for the memory tests:
 *
 *     php tests/Slow/generate-messy-csv.php <output.csv> [rows, default 200000]
 *
 * The file has a byte-order mark and CRLF line endings, and mixes valid rows with duplicates,
 * stale rows, role conflicts, bad emails and dates, missing fields, Windows-1252 bytes, quoted
 * fields and blank lines, so every action and reason appears. It is the same on every run.
 */

declare(strict_types=1);

use Random\Engine\Mt19937;
use Random\Randomizer;

if ($argc < 2 || $argc > 3) {
    fwrite(STDERR, "Usage: php tests/Slow/generate-messy-csv.php <output.csv> [rows]\n");
    exit(2);
}
$rows = (int) ($argv[2] ?? 200_000);
$out = fopen($argv[1], 'wb') ?: exit(1);
$random = new Randomizer(new Mt19937(20271215));

$firstNames = ['Aroha', 'Ben', 'Chloe', 'Daniel', 'Emma', 'Hemi', 'Isla', 'Jack', 'Mei', 'Oliver', 'Priya', 'Tama'];
$lastNames = ['Brown', 'Chen', 'Kaur', 'Ngata', 'Patel', 'Smith', 'Taylor', 'Walker', 'Williams', 'Wilson'];
$prefixes = ['ACC', 'BIO', 'CS', 'ECO', 'ENG', 'HIS', 'MAT', 'PHY'];

// Fields of recent valid rows, for duplicates, stale copies and role conflicts to copy.
$recent = [];
$baseIndex = 0;

$write = static function (array $fields) use ($out): void {
    fputcsv($out, $fields, ',', '"', '', "\r\n");
};
$localTime = static fn (string $start, int $minutes): string =>
    (new DateTimeImmutable($start))->modify("+{$minutes} minutes")->format('Y-m-d\TH:i:s');

// A valid row with a key of its own: each user has four courses.
$baseRow = static function () use (&$baseIndex, $random, $firstNames, $lastNames, $prefixes, $localTime): array {
    $user = intdiv($baseIndex, 4);
    $course = ($user + ($baseIndex % 4) * 37) % 200;
    $baseIndex++;
    $startDay = $random->getInt(0, 120);
    $role = $random->getInt(1, 100);

    return [
        "user{$user}@example.com",
        // One row in twenty gives the user another first name, so the name winner matters.
        $firstNames[($user + ($random->getInt(1, 20) === 1 ? 1 : 0)) % count($firstNames)],
        $lastNames[$user % count($lastNames)],
        $prefixes[$course % 8] . (100 + intdiv($course, 8)),
        $role <= 85 ? 'student' : ($role <= 95 ? 'teacher' : 'assistant'),
        (new DateTimeImmutable('2026-02-01'))->modify("+{$startDay} days")->format('Y-m-d'),
        (new DateTimeImmutable('2026-02-01'))->modify('+' . ($startDay + $random->getInt(30, 200)) . ' days')
            ->format('Y-m-d') . ' 17:00',
        $random->getInt(1, 10) === 1 ? 'suspended' : 'active',
        // January to March, clear of daylight saving changes.
        $localTime('2026-01-01', $random->getInt(0, 129_600)),
    ];
};

fwrite($out, "\xEF\xBB\xBF");
$write([
    'email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at',
]);

for ($i = 0; $i < $rows; $i++) {
    if ($i > 0 && $i % 5_000 === 0) {
        fwrite($out, "\r\n");
    }
    $kind = $recent === [] ? 1 : $random->getInt(1, 100);
    if ($kind <= 78) {
        // Valid, with a key of its own.
        $fields = $baseRow();
        $recent[$i % 500] = $fields;
    } elseif ($kind <= 82) {
        // Same key and role as an earlier row, as new or newer: duplicate_in_file.
        $fields = $recent[$random->pickArrayKeys($recent, 1)[0]];
        $fields[8] = $localTime($fields[8], $random->getInt(0, 600));
    } elseif ($kind <= 85) {
        // Same key and role as an earlier row, but older: stale_source.
        $fields = $recent[$random->pickArrayKeys($recent, 1)[0]];
        $fields[8] = $localTime($fields[8], -$random->getInt(1, 600));
    } elseif ($kind <= 87) {
        // Same email and course as an earlier row, another role: role_conflict_in_file.
        $fields = $recent[$random->pickArrayKeys($recent, 1)[0]];
        $fields[4] = $fields[4] === 'teacher' ? 'assistant' : 'teacher';
    } elseif ($kind <= 89) {
        $fields = $baseRow();
        $fields[0] = ['user@@example.com', 'no-at-sign.example.com', 'user@', 'two words@example.com'][$i % 4];
    } elseif ($kind <= 91) {
        $fields = $baseRow();
        match ($i % 5) {
            0 => $fields[5] = '2026-02-30',
            1 => $fields[8] = '2026-09-27T02:30:00', // in the daylight saving gap
            2 => $fields[5] = '15/03/2026',
            3 => $fields[6] = '2026-13-01',
            4 => [$fields[5], $fields[6]] = [$fields[6], substr($fields[5], 0, 10)], // ends_before_start
        };
    } elseif ($kind <= 93) {
        // Valid, with a Windows-1252 name: é, ë, ç, ü, ö.
        $fields = $baseRow();
        $fields[1] = ["Ren\xE9e", "Zo\xEB", "Fran\xE7ois", "J\xFCrgen", "Bj\xF6rn"][$i % 5];
    } elseif ($kind <= 95) {
        $fields = $baseRow();
        match ($i % 4) {
            0 => $fields[2] = '',
            1 => $fields[4] = 'tutor',
            2 => $fields[7] = 'pending',
            3 => array_pop($fields), // a field short
        };
    } else {
        // Valid, written untidily: case, spaces, quotes, UTF-8 accents, a line break in a field.
        $fields = $baseRow();
        $recent[$i % 500] = $fields;
        match ($i % 5) {
            0 => $fields[0] = '  ' . strtoupper($fields[0]) . ' ',
            1 => $fields[1] = '  ' . strtolower($fields[1]) . '   ' . 'ann ',
            2 => $fields[2] .= ', Jr',
            3 => $fields[1] = ['José', 'Zoë', "Rene\u{301}e"][$i % 3],
            4 => $fields[2] = "O'Brien\r\nSmith",
        };
    }
    $write($fields);
}
fclose($out);
