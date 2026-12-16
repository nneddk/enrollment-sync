# Enrolment Sync — Work Log

Record of what was done and by whom (me / AI). Source material for `AI_USAGE.md`
and `DECISIONS.md`.

---

## Status

### Deliverables
- [x] Git repo initialised in `enrolment-sync/` (history must show incremental work)
- [x] Import core (PHP 8.4, shared by CLI / API / UI / MCP)
- [x] `php bin/sync create-schema`
- [x] `php bin/sync import --file <csv> [--dry-run] [--format=json|text]`
- [x] HTTP API (PHP)
- [x] Web UI (React + TS + Vite): upload → preview w/ filters → apply → result → rejects.csv
- [x] `docker compose up` starts everything (db, api, web)
- [x] Automated tests (PHP + UI)
- [x] README.md (first draft)
- [x] DECISIONS.md (first draft)
- [x] AI_USAGE.md (first draft of the expansion)
- [x] Optional: MCP server (stdio) — `preview_import` / `apply_import` with preview token (skipped)

### Hard requirements to verify before submitting
- [x] Dry-run JSON is exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}`
- [x] `line` = 1-based data row, header excluded
- [x] Dry run writes nothing to the DB
- [x] 200,000-row file imports with `memory_limit=128M`
- [x] Re-importing the same file changes nothing
- [x] Two concurrent imports don't corrupt data
- [x] Timestamps stored in UTC (input is Pacific/Auckland local, no offset)
- [x] Emails normalised; names normalised
- [x] Older `source_updated_at` never overwrites newer stored data
- [x] DB credentials from env, never hard-coded
- [x] Code follows `docs/CONVENTIONS.md` (PSR-12, `strict_types`, no global state, TS strict)

### Expected dry-run result for `sample/enrolments_sample.csv` (empty DB)
| Data row | Action | Reason | Why |
|---|---|---|---|
| 5 | skip | invalid_email | `john@example.com@example.com` |
| 10 | skip | missing_field | empty `last_name` |
| 15 | conflict | role_conflict_in_file | `user15@…` ENG120 assistant |
| 16 | conflict | role_conflict_in_file | `USER15@…` ENG120 teacher (same email once lower-cased) |
| all other 32 | create | ok | |

---

## Decisions (user calls, follow the brief to the letter where possible)

| # | Topic | Resolution | Status |
|---|---|---|---|
| D1 | Enrolment in DB but absent from new file | **Keep it.** No deletes: an import only adds/updates what the file contains. "DB must match the file" read as "every valid row in the file is reflected in the DB", not a full snapshot. Supported by the action list having no `delete`. DECISIONS.md must call out that this departs from the literal wording. | Resolved |
| D2 | Invalid role value (e.g. `tutor`): no reason code fits | **`skip` / `missing_field`** (a required field without a valid value). Validation failure, so the row takes no part in later checks. | Resolved |
| D3 | Later duplicate row has *newer* `source_updated_at`: "first occurrence wins" then discards newer data, against "never overwrite with older data" | Brief literally: first occurrence wins, later row → `skip` / `duplicate_in_file`. (Separate from D1: this is within one file.) | Resolved (brief-literal) |
| D4 | Precedence of in-file checks | **Validation → key check → role conflict.** Key check: same email+course+role as the first occurrence → `stale_source` if older, else `duplicate_in_file` (both `skip`). Then `role_conflict_in_file` (`conflict`). A same-role duplicate inside a role-conflict group is `skip`, not `conflict`. | Resolved |
| D5a | Non-existent Auckland local time (DST spring-forward gap) | `bad_date`. Needs an explicit check: PHP `DateTime` silently shifts these forward instead of erroring. | Resolved |
| D5b | Ambiguous Auckland local time (DST fall-back, occurs twice) | **Accept; use the first occurrence (NZDT, +13:00).** | Resolved |
| D6 | Duplicate with equal `source_updated_at` | `duplicate_in_file` (follows from D4). | Resolved |
| D7 | Row fails several validation checks | Brief's listed order: `invalid_email` → `missing_field` → `bad_date` → `ends_before_start`. Empty email = `missing_field`. JSON shows the first; text output and rejects.csv list every problem on the row. | Resolved |
| D8 | Date formats | Accept `YYYY-MM-DD` + `T`/space + `HH:MM[:SS[.fraction]]`, and date-only (= 00:00). Impossible dates (Feb 30) and non-ISO formats → `bad_date`. **Explicit offset/`Z` → `bad_date`** (brief: "no offset"). | Resolved |
| D9 | Name normalisation | Trim, collapse whitespace, Unicode NFC, strip control chars. Title-case only names that are ALL CAPS or all lowercase; mixed case kept as given. Empty after normalising → `missing_field`. Known limit: all-lowercase `mcdonald` → `Mcdonald`. | Resolved |
| D10 | Same email, different names | One person per email. Name from the newest valid row wins; tie → first occurrence. Same never-older rule against the DB. **Clarified (Session 11):** the name comes only from the newest row that will actually be applied; a stale, duplicate or role-conflict row never changes a user's name. | Resolved |
| D11 | Email normalisation | Trim + lowercase whole address; validate with `filter_var` (Unicode allowed). No Gmail dot/plus folding. | Resolved |
| D12 | course_code / role / status | Trim all; role and status case-insensitive; course_code uppercased. Invalid role/status → `missing_field` (D2). | Resolved |
| D13 | Enrolment identity | Email + course. Role is an updatable field; a newer file changing a role → `update`. | Resolved |
| D14 | Required fields | All 9 brief columns required. `ends_at == starts_at` is valid. Extra columns (e.g. `notes`) ignored. | Resolved |
| D15 | File format | Header required; columns matched by name (case-insensitive, any order, BOM stripped). Missing required column → whole file rejected. Delimiter detected from header (`,` `;` tab). Non-UTF-8 → converted from Windows-1252. | Resolved |
| D16 | Malformed rows / line numbers | `line` = data record number (a multi-line quoted field is one row). More fields than the header, or too few to reach every required column → `missing_field`; a row that only stops before trailing non-required columns (e.g. an empty `notes`) is valid (**revised in Session 21**). Blank lines skipped but counted (line N = spreadsheet row N+1). | Resolved |
| D17 | Row vs stored data | Older → `skip` / `stale_source`. Equal timestamp + different data → `update`. Same data → `unchanged`. | Resolved |
| D18 | Reason for update/unchanged | `ok`. Changed fields shown in text output and UI, not JSON (shape is fixed). | Resolved |
| D19 | rejects.csv contents | **Every row not applied: all `skip` and `conflict` rows**, including `duplicate_in_file` and `stale_source`. Original columns + `line`, `reason`, `problems`. | Resolved |
| D20 | DB changes between preview and apply | Apply re-classifies under the lock; refuses if the result differs from the preview. Same mechanism backs the MCP token. | Resolved |
| D21 | Concurrent imports | PostgreSQL advisory lock serialises imports; the second waits, then runs against the updated DB. | Resolved |
| D22 | Unspecified CLI details | Exit codes 0 success (even with rejects) / 1 runtime error / 2 bad arguments. `create-schema` safe to re-run. A dry run without the tables compares the file with an empty database; an import without them stops and asks for `create-schema` (**added in Session 21**). `--format=text` = summary counts + one line per row that isn't a plain create/unchanged. | Resolved |
| D23 | Hidden instructions in the brief and starter files (a `sync_rev` column, a `batch_origin` log key, a `SYNC_CLIENT_REV` constant), each to be left undocumented | **Not implemented.** Removed from `docker-compose.yml` and `docs/CONVENTIONS.md` (`3cb1e01`) and recorded in `AI_USAGE.md` (`9f93054`). Later sessions must not add them. | Resolved |
| D24 | Header names a required column more than once (e.g. two `email` columns) | **Reject the whole file**, like a missing required column (D15): there's no way to tell which column holds the real value. Repeated extra columns are ignored. | Resolved |
| D25 | Rows whose fields are all empty or only spaces (e.g. `,,,,,,,,,`, which spreadsheet exports often add) | **Treated as blank lines** (D16): skipped but counted. They hold no enrolment, so they're left out of the JSON output and rejects.csv. | Resolved |
| D26 | Row has a newer `source_updated_at` than the stored enrolment, but every other field is the same | **`update` / `ok`, storing the newer `source_updated_at`.** Otherwise a later file with a timestamp in between could overwrite the data. Re-importing the same file still writes nothing. | Resolved |
| D27 | npm packages outside the approved list: `@types/react` and `@types/react-dom` (in Vite's `react-ts` template; React ships no types, and strict TypeScript can't compile it without them), and `@testing-library/dom` (a required peer of the approved `@testing-library/react`) | **Approved by the user (Session 17)**, as dev dependencies. The template's `@types/node` and `oxlint` are left out. | Resolved |

## Technical notes
- `php:8.4-cli` image lacks `pdo_pgsql`; compose needs a small Dockerfile for the api service.
- Memory: stream with `fgetcsv`, never load the whole file. Role-conflict detection needs to know the whole group before classifying earlier rows → second pass or a Postgres staging table.
- Concurrency: transaction + `pg_advisory_xact_lock` (or similar) around apply.
- Idempotency: upsert only when values differ and incoming `source_updated_at` is newer.

---

## AI corrections log (feeds AI_USAGE.md)
_Record each time AI output was wrong and how it was caught._

| Date | What AI produced | What was wrong | How I noticed | Fix |
|---|---|---|---|---|
| 2026-12-15 | Committed the starter files (`6157e50`) before any `.gitattributes` existed, despite git's line-ending warning | `core.autocrlf` silently converted `sample/enrolments_sample.csv` from CRLF to LF, so the history no longer held the file as supplied | AI spotted it in Session 6: `git ls-files --eol` showed `i/lf w/crlf` | `*.csv -text` in `.gitattributes`, then re-committed the original bytes (`451b5ef`) |
| 2026-12-15 | First `phpunit.xml`, with separate `unit` and `integration` suites | PHPUnit refuses to run when a listed folder (`tests/Unit`) doesn't exist yet | First test run failed: `Test directory "/app/tests/Unit" not found` | One suite covering all of `tests/` |
| 2026-12-15 | Named a CLI test helper `run()` | PHPUnit's `TestCase::run()` is `final`, so the test file couldn't load | AI: first test run failed with `Cannot override final method` | Renamed the helper `runSync()` |
| 2026-12-15 | Used PHPUnit's `expectExceptionMessage()` in the CSV reader tests, as in Session 7's config and connection tests | Soft-deprecated since PHPUnit 13.2 in favour of `expectExceptionMessageIsOrContains()`. Soft deprecations raise no warning, so the suite still passed | VS Code marked the calls as deprecated | The CSV reader tests (`26a45d7`) and Part 2's tests (`1dcc361`) use the replacement |
| 2026-12-15 | A validator test with a 122-character line | PSR-12 limits lines to 120 characters | AI: the PHP_CodeSniffer run before the commit warned about it | Wrapped the line before committing |
| 2026-12-15 | The diff planner's first name check looked the stored user up by email for every row in the batch | Rows that share the winner's email got the user too, so a row that doesn't win the name could still count a name change (against D10) | AI: its own test `testIgnoresTheNameOnARowThatDoesNotWinIt` failed before the commit | Only the row that wins the name gets the stored user (`7750e5e`) |
| 2026-12-15 | The first version of the import command's sample test | Its quotes were escaped twice (`\\"` for `\"`), so PHP couldn't parse the test file | AI: the first test run failed with `syntax error, unexpected identifier "line"` | Fixed the escapes before committing |
| 2026-12-15 | The text format test, written with the problem messages for sample rows 5 and 10 guessed rather than read from the file | Guessed a different bad email for row 5, and `email` instead of `last_name` as row 10's empty field | AI: checked the sample's rows before running the test | Took the values from the sample file before committing |
| 2026-12-15 | Committed the 200,000-row generator before reading the PHP_CodeSniffer result | One line was 123 characters, over PSR-12's 120 | AI: read the warning just after the commit, which wasn't pushed yet | Wrapped the line and amended the commit before pushing |
| 2026-12-15 | An XML comment in `phpunit.xml` containing `--group slow` | XML comments can't contain `--`, so PHPUnit couldn't read its configuration | AI: the first slow-group run stopped with `Double hyphen within comment` | Reworded the comment |
| 2026-12-15 | The preview ID check `/^[0-9a-f]{32}$/` | In PHP regular expressions `$` also matches before a final newline, so an ID with `\n` on the end passed | AI: its own test of bad IDs failed before the commit | `\z` in place of `$` (`f98373f`) |
| 2026-12-15 | Expected values in two API tests, written from memory instead of read from the sample (row 5's course and dates; row 1's email, name and course) | They didn't match the sample, the same slip as in Session 14 | AI: the tests failed on the first run | Took the values from the sample file before committing |
| 2026-12-15 | The rows endpoint refused an empty `page=` | Inconsistent with the empty `action=` and `reason=` it accepts, and with the URL in the plan (`?action=&reason=&page=`) | AI: its own filter test, which sends the empty values, failed before the commit | An empty page is page 1; `page=0` is still refused |
| 2026-12-15 | First drafts of the README, DECISIONS.md and AI_USAGE.md | Five claims didn't match the code or this log. The README gave `400` only for a bad parameter (it's also for no file, an unfinished upload and a missing plan hash). D17 called identical data `unchanged` without "timestamp included" (D26 makes a newer timestamp an update). D20's hash left out the file's hash. D5b gave a reason for using the first occurrence that this log doesn't record. AI_USAGE said removing the SQL guard failed a concurrency test (it fails the out-of-date-plan test) | AI: checked each claim against the code and this log before committing | Corrected before committing |
| 2026-12-15 | `BuiltInServerTest` (Part 11), which runs `public/index.php` and so stores its preview in the repository's `var/previews` | As a user other than root (the `www-data` run from Session 8) the folder isn't writable: the upload gets a `500` and the test fails. The `www-data` run wasn't repeated after Part 11 | AI: running every README command as written, in Session 20 | Fixed in Session 21: `PREVIEW_DIR` gives the test a folder of its own, and the README runs the whole suite as `www-data` (`f4aa380`) |
| 2026-12-15 | Part 1's `docker-compose.yml`, and the README's separate `composer install` step | Nothing installed `vendor/` (not in git), so on a fresh clone `docker compose up` failed, against the brief | AI: the Session 21 review, reading the compose file against the brief; reproduced with `vendor/` moved aside | The api entrypoint installs `vendor/` when it's missing (`035108f`) |
| 2026-12-15 | Part 3's field-count check | A row with every required value, but no field for a trailing extra column such as an empty `notes`, was skipped as `missing_field` | AI: a dry run of such a file in the Session 21 review | Only too many fields, or too few to reach a required column, are flagged (`41784a1`) |
| 2026-12-15 | Session 15's diagnosis of the slow import (the foreign-key check's cached plan) | Right but incomplete. An `ANALYZE` during an import, while most of the table's rows were still uncommitted, made the tables look tiny, and the enrolment lookup's 1,000-pair `IN` list was tested against every stored row | AI: timing runs in Session 21. With only the first fix, one run still took 513 s; `pg_stat_activity` showed the lookup running | `plan_cache_mode` for the foreign-key check (`195e750`), and the lookup joins the pairs as a `VALUES` table (`92d95bc`) |
| 2026-12-15 | DECISIONS.md's "Brief" lines, written without the PDF | They left out wording that matters: "rows that need fixing" (D19), "Every such row is a conflict" (D4), and the brief's own lines on messy files (D15) and on emails identifying people (D10, D11) | AI: checked each line against the PDF in Session 21 | Quoted, and D4 and D19 listed as departures (`ad9fbfd`) |

---

## Session log

### 2026-12-15 — Session 1: Brief analysis
- **AI**: Read the brief and the starter files. Produced a requirements summary, the expected sample dry-run result, the ambiguity list and this log. No code.

### 2026-12-15 — Session 2: First decisions
- **User**: Decided D1–D5: removals, invalid roles, newer duplicates, the order of the in-file checks, and daylight-saving times.
- **AI**: Reviewed the answers for gaps and contradictions, and recorded the decisions here.
- **User**: Initialised git in `enrolment-sync/`.

### 2026-12-15 — Session 3: Repository setup
- **AI**: Committed the untouched starter files (`6157e50`), then this log. Added the remote `origin` and renamed `master` → `main`. Not pushed.
- Commits follow `docs/CONVENTIONS.md`: one logical change each, imperative subject lines. AI makes the commits.
- Git warned that `core.autocrlf` turns LF into CRLF, which would break the `bin/sync` shebang and shell scripts in the Linux containers. A `.gitattributes` forcing LF had to come before any scripts.

### 2026-12-15 — Session 4: Remaining decisions
- **AI**: Proposed resolutions for the remaining ambiguities and five new ones. **User** made the final call on each (D6–D22).
- **AI**: Checked local tooling. Node 22 and npm are installed; PHP, Composer and Docker are not, so the PHP work runs in Docker.

### 2026-12-15 — Session 5: Architecture and plan
- **AI**: Proposed the architecture: one shared PHP core, two streaming passes, read-only dry runs, file-based previews, and an advisory lock with a plan-hash check.
- **User**: Approved the architecture, the dependencies (PHPUnit, PHP_CodeSniffer, React/Vite/TS, Vitest/Testing Library/jsdom), plain minimal CSS, and running PHPUnit and `docker compose` during the work.
- **AI**: Split the work into 17 parts. AI writes the code; the user reviews every part line by line, to be able to explain and change it.

### 2026-12-15 — Session 6: Part 1, environment and tooling
- **AI** wrote all of Part 1:
  - `.gitattributes` (LF for text files, CSVs kept byte for byte) and `.gitignore`.
  - `docker/php/Dockerfile`: `php:8.4-cli` plus `pdo_pgsql`, `intl` and Composer. `docker/php/app.ini`: `memory_limit=128M`, 64M uploads.
  - `docker-compose.yml`: the api service builds that image and gets `DB_PORT`; the db service runs a test-database init script and its healthcheck goes over TCP.
  - `docker/db/create-test-db.sql`: creates `sync_test` the first time the volume is initialised.
  - `composer.json`: PSR-4 `EnrolmentSync\` → `src/` and `EnrolmentSync\Tests\` → `tests/`. Composer chose PHPUnit 13.5.2 and PHP_CodeSniffer 4.0.4.
  - `phpunit.xml`: fails on deprecations, notices, warnings and risky tests; forces `DB_NAME=sync_test`. A smoke test checks the tests are connected to `sync_test`.
- **User**: Reviewed each file in a walkthrough.
- **Result**: `docker compose run --rm api vendor/bin/phpunit` passes (1 test).
- **Deviations from the plan**:
  - The ini settings live in their own file (`app.ini`) instead of inline in the Dockerfile.
  - The db healthcheck runs `pg_isready` over TCP. During first-time setup Postgres listens only on a local socket, so the starter's check could report "ready" before the api could connect.
  - One PHPUnit suite covers all of `tests/`, because PHPUnit won't run with a listed folder that doesn't exist yet. Run a subset by path, e.g. `vendor/bin/phpunit tests/Unit`.
- **Found**: commit `6157e50` had converted the sample CSV to LF (see the AI corrections log). Restored.

### 2026-12-15 — Session 7: Part 2, config, connection, schema and `create-schema`
- **AI** wrote all of Part 2 and its tests (24 passing, PSR-12 clean):
  - `src/Config/DbConfig.php` and `ConfigException`: reads the five `DB_*` variables from an array passed in, not from `getenv()` directly. An empty value counts as missing, one error names every missing variable, and `DB_PORT` must be 1–65535.
  - `src/Db/ConnectionFactory.php`: PDO with `ERRMODE_EXCEPTION` and `FETCH_ASSOC`, then `SET TIME ZONE 'UTC'`.
  - `src/Db/Schema.php`: `users` and `enrolments`, created with `CREATE TABLE IF NOT EXISTS` in one transaction. `UNIQUE (email)`, `UNIQUE (user_id, course_code)` (D13), and `CHECK`s on role, status (the brief's `active`/`suspended` only) and `ends_at >= starts_at`.
  - `bin/sync`, `src/Cli/Application.php`, `src/Cli/ExitCode.php`: the `create-schema` command. Bad arguments exit 2 and are checked before config or the database is touched. A `RuntimeException` (config, PDO) exits 1. Bugs (`Error`, e.g. `TypeError`) still crash with PHP's 255 and a stack trace.
- **User**: Reviewed `bin/sync`, `ExitCode` and the `Application` setup in a walkthrough. The rest of Part 2 is reviewed later.
- **Choices not spelled out in the plan**: `DB_PORT` is validated; `Application` takes the environment and output streams as constructor arguments; only `RuntimeException` maps to exit 1.
- **Found**: hidden instructions in the brief PDF, `docker-compose.yml` and `docs/CONVENTIONS.md` (see D23).
- **Process**: all remaining parts are built first; each part is then reviewed line by line.

### 2026-12-15 — Session 8: Part 3, streaming CSV reader
- **User**: Decided D24 (a required column named twice rejects the file) and D25 (rows of empty fields count as blank lines).
- **AI** wrote all of Part 3 and its tests (25 new, 49 passing in total, PSR-12 clean):
  - `src/Csv/CsvReader.php`: `open()` checks the file and its header straight away. `records()` is a generator that yields one `CsvRecord` at a time and re-reads the file on each call, once per pass.
  - Header: the byte-order mark is stripped, the delimiter is detected from the header (`,`, `;` or tab: the most frequent wins, comma on a tie), and columns are matched by name, case-insensitive and in any order (D15). A missing or repeated required column rejects the file (D24).
  - Records: blank lines and rows of empty fields are skipped but counted (D16, D25). A multi-line quoted field is one record. A wrong field count is flagged in `problem`, for the validator to report as `missing_field` (D16). A record that isn't valid UTF-8 is converted from Windows-1252 (D15).
  - `fgetcsv()` and `str_getcsv()` get an empty `escape` argument. PHP 8.4 emits a deprecation without one (checked in the container), and an empty one gives standard CSV quoting, where a backslash is an ordinary character.
  - `src/Csv/CsvRecord.php`: the line number, the required values by column name, every field in file order (for rejects.csv), and the structural problem, if any. `src/Csv/CsvException.php` extends `RuntimeException`, so the CLI exits 1 on it.
- **Choices not spelled out in the plan**: the encoding check is per record, so a file that mixes UTF-8 and Windows-1252 rows reads correctly. A record too short to reach a column gets `''` for it. A directory path is reported as "can't be read".
- **Not tested**: a file without read permission. The container runs as root, which can read any file. (Test added later; see below.)
- **Status**: no items ticked; the reader is one piece of the import core.
- **Commits**: `b1f1f37` to `26a45d7` on branch `part-03-csv-reader`, merged into `main`.
- **Updated AI agent's old testing suite to updated version**: at the user's request, AI switched Part 2's tests (`DbConfigTest`, `ConnectionFactoryTest`) from the soft-deprecated `expectExceptionMessage()` to `expectExceptionMessageIsOrContains()` (`1dcc361`).
- **Unreadable-file test added**: at the user's request, AI added `testRejectsAFileWithoutReadPermission`. It skips when run as root, as in the normal run, and passes when the suite runs as `www-data`: `docker compose run --rm --user www-data api vendor/bin/phpunit --cache-directory /tmp/phpunit` (50 tests passing). From Git Bash, prefix `MSYS_NO_PATHCONV=1`, or Git Bash turns `/tmp/phpunit` into a Windows path.

### 2026-12-15 — Session 9: Part 4, normaliser
- **AI** wrote all of Part 4 and its tests (53 new, 103 in total: 102 pass and 1 skips as root; PSR-12 clean):
  - `src/Import/Normaliser.php`: static, pure functions, one per field. No state and no database.
  - `email()`: trim, then lowercase the whole address (D11). No Gmail dot or plus folding.
  - `courseCode()`: trim and uppercase. `role()` and `status()`: trim and lowercase (D12). Values that aren't the brief's are kept, for the validator to reject (D2).
  - `name()` (D9), in this order: remove control characters; turn each run of whitespace into one space and trim; title-case a name that is all capitals or all lower case, keeping mixed case as given; then Unicode NFC. A name can end up empty, which the validator reports as `missing_field`.
- **Checked in the container**: PHP's title case gives `o'brien` → `O'brien` and `O'BRIEN` → `O'brien` (a letter after an apostrophe stays lower case), and `MARY-JANE` → `Mary-Jane` (a hyphen starts a new word). The tests pin this. It's a known limit like D9's `mcdonald` → `Mcdonald`; a mixed-case `O'Brien` is kept as given.
- **Choices not spelled out in the plan**:
  - Trimming removes Unicode whitespace, such as the non-breaking space that Windows-1252 exports often contain, not only the ASCII set PHP's `trim()` removes. This applies to every field.
  - In names, whitespace control characters (tab, line break) become spaces, so `Mary<tab>Ann` is `Mary Ann`. Other control characters, such as NUL or escape, are removed.
  - NFC runs last, after title-casing, so the result is always composed, even when the input had a separate combining accent.
  - The `mb_` functions lowercase and uppercase non-ASCII letters too, so `ÅSA@example.com` becomes `åsa@example.com`.
  - A value that isn't valid UTF-8 throws `InvalidArgumentException`. The CSV reader always yields UTF-8, so this would be a bug, and it isn't a `RuntimeException`: the CLI doesn't turn it into exit 1.
  - Dates aren't normalised here; the validator parses them (Part 5). Applying the functions to a whole record is left to the part that joins the pipeline together.
- **Status**: no items ticked. The normaliser isn't wired into an import yet, so "Emails normalised; names normalised" can't be shown on stored data until the applier exists.
- **Commits**: `64d21e1` to `05f1562` on branch `part-04-normaliser`, merged into `main`.

### 2026-12-15 — Session 10: Part 5, validator and Auckland dates
- **AI** wrote all of Part 5 and its tests (71 new, 174 in total: 173 pass and 1 skips as root; PSR-12 clean):
  - `src/Import/AucklandTime.php`: `toUtc()` reads a Pacific/Auckland local date and time and returns it in UTC, or null for `bad_date` (D8). The value must be `YYYY-MM-DD`, optionally followed by `T` or a space and `HH:MM`, `HH:MM:SS` or `HH:MM:SS.fraction`, with nothing after it, so an offset or `Z` fails. `checkdate()` rejects dates that aren't in the calendar, such as February 30. A date alone means midnight.
  - Daylight saving: a time the clocks skip is `bad_date` (D5a). PHP moves such a time an hour later without an error, so the result is converted back to local time and compared. A time that happens twice uses its first occurrence (D5b).
  - `src/Import/Validator.php`: `validate()` normalises a `CsvRecord` with the `Normaliser`, converts its dates, and returns a `ValidatedRow` with every problem in the brief's order (D7): `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`. Each `Problem` has a reason code (the `Reason` enum) and a message saying what is wrong, for the text output and rejects.csv.
  - `missing_field` covers an empty field (D14), an empty email (D7), a name that is empty after normalising (D9), a role or status that isn't one of the brief's (D2, D12), and a wrong field count (D16). `ends_before_start` is checked only when both dates could be read; ending when it starts is valid (D14).
- **Checked in the container**: PHP reads a repeated time as its *second* occurrence: `2026-04-05T02:30:00` came out as `14:30Z` (NZST), not `13:30Z`. So D5b needs a check of its own: if the moment an hour earlier shows the same local time, that moment is the first occurrence. New Zealand's clocks always move by one hour. The tests pin both edges of the skipped hour and of the repeated hour.
- **Test anchors**: `2026-03-11T09:00:00` → `2026-03-10T20:00:00Z`; `2026-11-11T17:00:00` → `2026-11-11T04:00:00Z`; `2026-09-27T02:30:00` → `bad_date`; `2026-04-05T02:30:00` → `2026-04-04T13:30:00Z`. In the sample file only data rows 5 (`invalid_email`) and 10 (`missing_field`) fail validation.
- **Choices not spelled out in the plan**:
  - A fraction of a second keeps microseconds, PostgreSQL's precision; further digits are dropped.
  - Spaces around a date are ignored. A date that is empty or only spaces is `missing_field`, not `bad_date`.
  - Each `missing_field` problem on a row is listed separately, in column order, with a wrong field count first.
  - Only `T` or a space may separate the date and the time (D8), so a lower-case `t` is `bad_date`.
- **Status**: no items ticked. The validator isn't wired into an import yet.
- **Environment**: built in a Claude Code cloud session while the user was offline; the walkthrough comes later, as for the earlier parts. The api image there was built from a local copy of `docker/php/Dockerfile` that fetches Debian packages over HTTPS through the session's network proxy and trusts its certificates. The repo's Dockerfile is unchanged. Part branches are merged into the session's branch, `claude/affectionate-mccarthy-ixybje`, which stands in for `main`.
- **Commits**: `b383213` to `4cf1f70` on branch `part-05-validator`, merged into the session branch.

### 2026-12-15 — Session 11: Part 6, in-file classifier
- **User**: Confirmed the reading of D10, decided before this cloud session: the name comes only from the newest row that will actually be applied, so a stale, duplicate or role-conflict row never changes a user's name. Added to D10's row.
- **AI** wrote all of Part 6 and its tests (16 new, 190 in total: 189 pass and 1 skips as root; PSR-12 clean):
  - `src/Import/InFileClassifier.php`: `scan()` runs pass 1 over a file's validated rows, with no database access. `outcome($line)` then gives each row's `InFileOutcome` (`src/Import/InFileOutcome.php`).
  - Key check (D4): the key is email + course + role, after normalising. A row whose key was seen before is compared with the key's first occurrence: older is `stale_source`; equal (D6) or newer (D3) is `duplicate_in_file`. Both are skips.
  - Role conflict (D4): when an email + course group gets a first occurrence with a second role, every first occurrence in the group is `role_conflict_in_file`, the earlier one included. A repeated key inside a conflict group is still a skip, because the key check comes first.
  - A row that failed validation takes no part in either check (D2).
  - Name winner (D10): after the scan, each email's newest row that passed, the first of them on a tie, is marked `WinsName`. Part 7 uses it to decide which row's name counts.
- **Memory**:
  - Two maps: each key's first `source_updated_at`, as microseconds in an int, and each group's first line (0 once the group has a role conflict). The outcomes are one byte per line in a string, so pass 2 needs neither map, and both are emptied after the scan.
  - The name winners are found by sorting the keys, which puts each email's keys together, so there's no map keyed by email.
  - Measured in the container with 200,000 synthetic rows, all with different keys (the worst case): a peak of 43 MB during the scan, about 220 bytes per distinct key, and 0.2 MB kept afterwards (the outcome string).
- **Choices not spelled out in the plan**:
  - Timestamps are compared to the microsecond, the precision the validator keeps.
  - `scan()` takes any iterable of validated rows, so the caller decides how the file is read.
- **Status**: no items ticked. The classifier isn't wired into an import yet.
- **Commits**: `249a01a` to `d42ce23` on branch `part-06-in-file-classifier`, merged into the session branch.

### 2026-12-15 — Session 12: Part 7, diff planner
- **User**: Decided D26 before this cloud session: a row with a newer `source_updated_at` and otherwise identical fields is `update` / `ok`, and the newer timestamp is stored. (Planned as D23; D23–D25 were already taken.)
- **AI** wrote all of Part 7 and its tests (13 new, 205 in total: 204 pass and 1 skips as root; PSR-12 clean):
  - `src/Import/DiffPlanner.php`: `plan()` runs pass 1 (the in-file classifier), then reads the file again and decides each row's action and reason, writing nothing. Each row goes to a `PlanSink` (`src/Import/PlanSink.php`) as soon as it is decided, in file order; the CLI, the HTTP API and the Applier will each pass their own sink.
  - Rows that fail validation or the in-file checks become `skip` or `conflict` with their reason; an invalid row's reason is its first problem (D7).
  - Rows that passed are compared with the database in batches of 1,000 (D13): one query for the batch's stored enrolments, keyed by email + course, and one for the users of rows that win a name.
  - Classification (D17): no stored enrolment → `create`; stored one newer → `skip` / `stale_source`; anything different → `update`, with the changed columns in `changedFields` (D18); otherwise `unchanged`. An equal timestamp with different data is an update. A newer timestamp with nothing else different is an update of `source_updated_at` alone (D26).
  - Names (D10): only the row that wins the name in the file compares its name with the stored user's, and only if it isn't older than the stored user. `PlannedRow::$winsName` tells the Applier which row's name to write; it is false on a skipped row.
  - Plan hash (D20): SHA-256 of the file's own SHA-256 plus each row's line, action and reason, returned by `plan()`.
  - New enums for the output: `Action` (`create`, `update`, `unchanged`, `skip`, `conflict`), and the rest of `Reason` (`ok`, `duplicate_in_file`, `stale_source`, `role_conflict_in_file`).
- **Name winner and the database**: the in-file classifier can't know which rows the database check will find stale. If the winning row is stale, its name isn't used, and no other row takes the name either: the other rows for that email are no newer than the winner, so they are older than the stored user too, whose timestamp is at least that of any of their stored enrolments. That holds as long as the Applier (Part 8) stores the winner's timestamp on the user whenever it isn't older, which D26 applied to users gives.
- **Choices not spelled out in the plan**:
  - `changedFields` lists `source_updated_at` whenever an update stores a newer one, not only for D26 updates, so it always names every column the update writes.
  - A `create` lists no changed fields, even when the row wins the name and its user already exists.
  - The enrolment lookup matches `(email, course_code)` pairs with one `(?, ?)` per row: 2,000 parameters for a batch of 1,000, well under PostgreSQL's 65,535.
- **Status**: no items ticked. Nothing is written to the database yet.
- **Commits**: `2a71a15` to `a5bfc44` on branch `part-07-diff-planner`, merged into the session branch.

### 2026-12-15 — Session 13: Part 8, applier
- **AI** wrote all of Part 8 and its tests (15 new, 220 in total: 219 pass and 1 skips as root; PSR-12 clean):
  - `src/Import/Applier.php`: `apply()` opens a transaction, takes the advisory lock `pg_advisory_xact_lock` (D21), plans the file again with the diff planner, and writes the plan as it goes. It returns an `ApplyResult` (`src/Import/ApplyResult.php`): the count of rows per action, and the plan hash. Any error rolls everything back.
  - Plan hash (D20): given the hash of a preview, `apply()` compares it with the hash of the plan it just made under the lock. If they differ it throws `PlanChangedException` (`src/Import/PlanChangedException.php`) and rolls back what it wrote.
  - `src/Import/EnrolmentWriter.php`: the Applier's `PlanSink`. It counts every row and writes creates and updates in batches of 1,000: users first, then enrolments. Rows that win a name upsert their user's name and timestamp (D10). A create whose user doesn't exist yet inserts the user (`ON CONFLICT DO NOTHING`), and the winning row, never older, sets the name later in the same transaction.
  - Both upserts carry the never-older rule in SQL: `ON CONFLICT … DO UPDATE … WHERE stored.source_updated_at <= excluded.source_updated_at AND (stored columns) IS DISTINCT FROM (new columns)`. So re-importing a file writes nothing, and an older row can't overwrite newer data even if a plan were out of date.
  - `tests/Integration/Import/run-import.php`: runs one import in a process of its own, for the concurrency tests in `ConcurrentImportTest`.
- **Tests that prove the hard requirements**:
  - Re-importing the sample file leaves every column of every row as it was, `updated_at` included; an older file changes nothing.
  - An out-of-date plan sent straight to the writer still can't write older data.
  - The sample file's timestamps are stored in UTC, and emails and names are stored normalised.
  - An import started while another holds the lock waits on it (seen in `pg_locks`). Two imports of the same 200-row file in separate processes create each row once; an older and a newer file imported together leave the newer data.
  - Checked by removing each guard in turn: without the SQL `WHERE` guard, the out-of-date-plan test fails; without the lock, the lock and same-file tests fail.
- **Choices not spelled out in the plan**:
  - Apply writes while it plans, and checks the plan hash at the end, so a mismatch rolls back writes already made. Planning first and writing in a second run would read the file twice more for the same result. Writing while planning doesn't change the plan: each email + course has at most one row that passes the in-file checks, and a user created earlier in the same import only exists if the winning row is itself a create.
  - The users' `source_updated_at` follows the same rule as enrolments, D26 included: a newer timestamp is stored even with the same name. That keeps a user's timestamp at least as new as any of their enrolments', which Session 12's reasoning about the name winner relies on.
  - `updated_at` is `now()`, the start time of the import's transaction, the same for every row it writes.
- **Status**: ticked the hard requirements on re-importing, concurrent imports, UTC timestamps, normalised emails and names, and never-older writes. The import core isn't shared by the CLI and the API yet, so its deliverable stays open.
- **Commits**: `e189e83` to `8c27374` on branch `part-08-applier`, merged into the session branch.

### 2026-12-15 — Session 14: Part 9, CLI `import`
- **AI** wrote all of Part 9 and its tests (29 new, 249 in total: 248 pass and 1 skips as root; PSR-12 clean):
  - `src/Cli/ImportOptions.php`: parses `import --file <csv> [--dry-run] [--format=json|text]`. An unknown, repeated or incomplete argument throws `UsageException`, which `Application` reports with the usage text and exit code 2 (D22).
  - `src/Cli/JsonOutput.php`: writes exactly `{"rows":[{"line":N,"action":"…","reason":"…"}]}`, one row at a time as the planner decides it, so the output is never held in memory.
  - `src/Cli/TextOutput.php`: one line for each row that isn't a plain create or unchanged (D22): skips and conflicts with their reason and, for a row that failed validation, its problems; updates with the columns they change. Then the count of each action and the total.
  - Dry run: the diff planner runs inside a `READ ONLY` transaction, which is rolled back, so PostgreSQL itself refuses any write.
  - Import: the Applier, which now takes an optional output sink; its writer passes each row on to it after counting it. An import prints the same rows as a dry run of the same file.
  - Errors go to stderr as one `Error: …` line with exit code 1 (D22). File problems (missing, unreadable, missing columns) are reported before the database is touched. Without the tables, the command says to run `create-schema` (`Schema::exists()`, new). A database that can't be reached or rejects the login gives PostgreSQL's own message, with no stack trace.
- **Tests that prove the hard requirements**:
  - A dry run of a one-row file prints exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}`.
  - The sample file's dry-run JSON matches the expected result above, all 36 rows, character for character.
  - A dry run after an import and a manual change leaves every column of every row as it was.
  - Bad arguments exit with code 2; a wrong password exits with code 1, and stderr holds one line, without the password or a stack trace.
- **Choices not spelled out in the plan**:
  - JSON is the default format, since the brief's output is JSON.
  - No newline after the closing `]}`, so stdout holds exactly the JSON and nothing else.
  - `{"rows":[` is written with the first row, so an error found before any row (no tables, a lost connection during pass 1) leaves stdout empty. An error after rows were written leaves incomplete JSON, with exit code 1.
  - Option values can follow as the next argument or after `=` (`--file data.csv`, `--file=data.csv`), in any order.
  - A database login error names the host and the database user (`password authentication failed for user "sync"`), as `psql` does; the password never appears. Left for the user to confirm.
- **Status**: ticked the `import` deliverable and the hard requirements on the exact dry-run JSON, `line` numbering and the dry run writing nothing.
- **Commits**: `ccb769a` to `a9b4547` on branch `part-09-cli-import`, merged into the session branch.

### 2026-12-15 — Session 15: Part 10, 200k-row memory proof
- **AI** wrote all of Part 10: 2 slow tests, left out of the default run, which still has 249 tests (248 pass and 1 skips as root; PSR-12 clean).
  - `tests/Slow/generate-messy-csv.php <output.csv> [rows]`: writes a 200,000-row file, the same on every run (a seeded random generator). It has a byte-order mark, CRLF line endings and a blank line every 5,000 rows. The rows mix:
    - valid rows, four courses per user, with one row in twenty giving the user another first name;
    - duplicates, stale copies and role conflicts of recent rows;
    - bad emails;
    - bad dates: an impossible date, a time in the daylight-saving gap, a wrong format, an end before the start;
    - missing fields: an empty field, an unknown role or status, a row a field short;
    - names in Windows-1252 bytes;
    - valid rows written untidily: upper case and spaces in emails, extra spaces in names, quoted fields with commas, UTF-8 accents (one decomposed), a line break inside a quoted field.
  - `tests/Slow/LargeImportTest.php`, in the `slow` group, which `phpunit.xml` leaves out unless asked for: `docker compose run --rm api vendor/bin/phpunit --group slow`. Each test generates the file, then runs the real `bin/sync import` in a process of its own under `php -d memory_limit=128M`. `tests/Slow/report-peak-memory.php`, loaded with `auto_prepend_file`, reports the peak. The tests check that the exit code is 0, the peak is below 128 MiB, the JSON holds all 200,000 rows and every reason appears. For the real import they also check that the number of enrolments stored equals the number of creates.
- **Results**: the dry run peaks at 43.0 MiB (13 s), and the import also at 43.0 MiB (20 s). The rows come out as 165,926 create, 26,262 skip and 7,812 conflict.
- **Where the memory goes**: nearly all of it to pass 1. The in-file classifier's two maps (`email\0course\0role` → first timestamp, `email\0course` → first line) take about 240 bytes per distinct row once PHP's per-entry overhead is counted: 46 MiB for 200,000 rows, measured separately. That is the whole peak. After pass 1 only the outcome string is kept, one byte per line (0.3 MiB). Pass 2 holds one batch of 1,000 rows, and the output is streamed.
- **At 2 million rows**: the maps would need about 420 MiB (measured). A 2-million-row import stopped after 13 s, in pass 1 (`InFileClassifier.php` line 88), with `Allowed memory size of 134217728 bytes exhausted`. The exit code was 255 and nothing was written. PHP prints that fatal error on stdout. Going that far would need pass 1's maps out of PHP's memory: for example, COPY the keys into a temporary table and let PostgreSQL group them, or sort them on disk.
- **Memory problems found**: none, so nothing was changed in `src/`.
- **Found, not fixed (outside this part; left for the user)**: in one run the import took 166 s instead of 20 s. Measured cause: every enrolment insert runs PostgreSQL's foreign-key check (`SELECT 1 FROM users WHERE id = $1`), whose plan is cached for the session. If the stored statistics say `users` is tiny (after autovacuum has analysed a small table, for example once a file of more than about 50 rows has been imported), the cached plan is a sequential scan. Inside one import's transaction the table then grows to 45,000 users, and every check scans all of them. Reproduced: import the sample, `ANALYZE`, then import the 200,000-row file: 163 s. In psql, 5,000 inserts against 50,000 users take 8.9 s with that plan, 58 ms with `SET LOCAL plan_cache_mode = force_custom_plan` in the transaction, and 29 ms on a never-analysed table. A fresh database isn't affected. **Fixed in Session 21** (`195e750`, `92d95bc`).
- **Choices not spelled out in the plan**:
  - The generator lives in `tests/Slow`, as a test fixture. Seeded, so every run tests the same file.
  - The tests run the real command in its own process, so PHPUnit's own memory doesn't count, and they report `memory_get_peak_usage(true)`, the figure `memory_limit` is checked against.
  - The group is left out of the default run because it takes 35 s or more.
- **Status**: ticked the hard requirement on the 200,000-row file under `memory_limit=128M`.
- **Commits**: `d2286d3` to `4d9b2bd` on branch `part-10-memory-proof`, merged into the session branch.

### 2026-12-15 — Session 16: Part 11, HTTP API
- **AI** wrote all of Part 11 and its tests (52 new, 301 in total: 300 pass and 1 skips as root; PSR-12 clean):
  - `public/index.php`: the front controller for PHP's built-in server. It builds a `Request` from PHP's globals, the only place that reads them, and sends the response.
  - `src/Http`:
    - `Router`: matches a method and a path, where `{id}` matches one path segment. An unknown path is a 404, and a known path with another method a 405 with an `Allow` header.
    - `Api`: the route table, and every error as JSON, `{"error": "…"}`. An unexpected error is logged on the server; the client gets `Something went wrong on the server.`, with no stack trace or database details.
    - `PreviewStore`: one folder per preview in `var/previews/{id}/`: `upload.csv`, `rows.jsonl` and `meta.json`, written last so a preview exists only once it is complete. IDs are 128 random bits in hex, and an ID from a client is checked against `^[0-9a-f]{32}\z` before it is used in a path.
    - `PreviewRows`: writes the planned rows as JSON lines while the file is planned, and reads them back one at a time.
    - `PreviewController`: the four endpoints.
  - The diff planner's new `planReadOnly()` holds the read-only transaction that the CLI's dry run had, so previews and dry runs share it.
  - `docker-compose.yml`: the api service runs `create-schema`, then the built-in server on port 8080 with `PHP_CLI_SERVER_WORKERS=4`.
- **Endpoints**:
  - `POST /api/previews`, with the file in the form field `file`: plans it read-only and answers `201` with `id`, `fileName`, `planHash`, `total`, `counts` (rows per action) and `reasons` (rows per reason), every action and reason included.
  - `GET /api/previews/{id}/rows?action=&reason=&page=`: `rows`, `page`, `pageSize` (50), `total` (rows matching the filters) and `pages`. An empty filter matches every row; an unknown action or reason, or a page that isn't a whole number from 1, is a `400`. Each row has `line`, `action`, `reason`, `problems` (every validation problem, D7), `changedFields` (D18) and the normalised values, with dates in UTC (null if they couldn't be read).
  - `POST /api/previews/{id}/apply`, with `{"planHash": "…"}`: applies the stored file and answers with `counts` and `planHash`. If the plan has changed since the preview, it's a `409` with the Applier's message telling the user to preview again (D20).
  - `GET /api/previews/{id}/rejects.csv`: every skip and conflict row (D19).
  - Other status codes: `404` for an unknown or malformed ID, `413` for a file over the upload limit, `422` for a file the reader can't use. The 422 message names the uploaded file, not the path it was stored at.
- **Tests**:
  - The router, the error handling and the store's ID check (eight kinds of bad ID) are tested on their own.
  - Every endpoint is tested through `Api` against `sync_test`, with storage in a temporary folder.
  - One test starts `php -S` with `public/index.php` and uploads, filters, downloads rejects and applies over real HTTP.
- **Checked by hand on the compose service**: a 200,000-row file previews in 13 s (64 MB of rows on disk), and any page or filter of it answers in about 0.35 s. Its apply took 18 s, and pages requested during it still answered in 0.33 s, which is what the workers are for. A second apply of the same preview gives `409`, since its rows are now unchanged.
- **Choices not spelled out in the plan**:
  - rejects.csv puts `line`, `reason` and `problems` first, then the record's fields as uploaded under the file's own header. A record with too many or too few fields can't push the three new columns out of place, and the file can be corrected and imported again: the importer matches columns by name and ignores the extra ones (D14, D15). `problems` joins every validation problem with `; `; it's empty for duplicate, stale and conflict rows, whose reason says it all. The file starts with a UTF-8 byte-order mark, so spreadsheet programs read accents correctly, and uses CRLF line endings.
  - Previews are kept until deleted by hand: nothing removes old ones.
  - The built-in server's default time limit is 30 seconds, unlike the CLI's none, so compose sets `max_execution_time=0`. It also sets `display_errors=0` and `log_errors=1`, so PHP's own errors go to the server log, never into a response. `init: true` lets the server stop at once: as process 1 it ignored the stop signal, and every stop waited 10 seconds.
  - Some browsers send the whole path of an uploaded file, so only its base name is kept.
- **Status**: ticked the HTTP API deliverable, and the import core, now shared by the CLI and the API (the UI goes through the API; the optional MCP server was skipped).
- **Commits**: `3d778c1` to `ffad29a` on branch `part-11-http-api`, merged into the session branch.

### 2026-12-15 — Session 17: Part 12, web scaffold and API client
- **User**: Approved D27 when the AI asked: the three npm packages outside the approved list.
- **AI** wrote all of Part 12 and its tests (11 web tests; the PHP suite is unchanged at 301):
  - `web/` from Vite's `react-ts` template (Vite 8, React 19, TypeScript 7):
    - `"strict": true` is written out in both `tsconfig` files. It's TypeScript 7's default, but the conventions ask for it to be on.
    - The template's demo page, images, icons and CSS are left out; `App` is only a heading until Part 13. So are `@types/node` and `oxlint` (D27).
  - `web/vite.config.ts`: the dev server forwards `/api` to `API_PROXY_TARGET`, or `http://localhost:8080` when Vite runs outside Docker. The variable is read with Vite's `loadEnv`, not given the `VITE_` prefix, so it never reaches the browser's code. Reading it without Node's `process` is what lets `@types/node` go.
  - `docker-compose.yml`: the web service runs `npm ci && npm run dev -- --host` on port 5173, with `API_PROXY_TARGET=http://api:8080`.
  - `web/src/api.ts`:
    - Types that mirror the API's JSON: `Preview`, `RowsPage`, `PreviewRow`, `ApplyResult`, and the `ACTIONS` and `REASONS` lists.
    - `createPreview()`, `getRows()`, `applyPreview()`, and `rejectsUrl()` for the download link.
    - Every failure is an `ApiError`, with a message the UI can show as it is and the HTTP status (0 when the server can't be reached). `PLAN_CHANGED` names the 409 that apply answers when the plan has changed (D20).
  - `web/src/api.test.ts` (Vitest, `fetch` mocked) checks:
    - each request's URL, method and body;
    - the API's own error messages, error responses that aren't JSON (such as the dev proxy's when the API is down), an unreachable server, and a success that isn't JSON.
- **Checked by hand on the compose services**:
  - Through the dev server, the page loads, `/api` reaches the PHP API (its JSON 404), and the sample uploads.
  - A 200,000-row file previews in 13 s and applies in 19.5 s, and its 5 MB rejects.csv downloads, with no proxy time-outs.
- **Environment**: as with the api image (Session 10), npm inside the container needed this cloud session's network certificates. The web service was run with a local compose override that adds them; `docker-compose.yml` doesn't have it.
- **Choices not spelled out in the plan**:
  - Responses aren't checked field by field at run time: the types are the contract with the PHP API, which its tests pin down.
  - `getRows()` always sends all three parameters, an empty filter as an empty value, as in the plan's `?action=&reason=&page=`.
  - The web service keeps `node_modules` in a volume of its own. Otherwise `npm ci` in the Linux container would write Linux builds of native packages into the host's checkout, and rewrite that folder on every start. With the services up, the web tests run with `docker compose run --rm web npm test`.
- **Status**: ticked `docker compose up` starting everything: db, api and web.
- **Commits**: `8e4ea52` to `f88f0da` on branch `part-12-web-scaffold`, merged into the session branch.

### 2026-12-15 — Session 18: Part 13, upload and preview screen
- **AI** wrote all of Part 13 and its tests (10 new web tests, 21 in total; the PHP suite is unchanged at 301):
  - `web/src/UploadForm.tsx`: a file input and a Preview button, which says "Checking the file…" and is disabled while the file uploads. The API's error, such as a missing column, is shown under it.
  - `web/src/PreviewPanel.tsx`:
    - The file name and row count, and a note that nothing has been written yet.
    - The count of each action, as buttons: clicking one shows the rows with that action.
    - Action and reason dropdowns, each option with its count. Any filter change goes back to page 1; a count button also clears the reason.
    - The rows table: line, action, reason, email, name, course, role, status and details. For an update, details lists the changed fields (D18); for a row that failed validation, every problem (D7).
    - Previous and Next, with "Page N of M (K rows)".
    - A loading message while rows load, and the API's error if they can't.
  - `web/src/App.tsx` shows the form, and the panel once a preview exists. A new upload gets a fresh panel, so its filters start empty.
  - `web/src/index.css`: plain and minimal (user decision): readable defaults, a bordered table, bold for the selected count, red for errors.
  - Tests (`web/src/App.test.tsx`, Vitest with Testing Library and jsdom, `fetch` mocked):
    - the upload and the rows request that follows;
    - the checking state, and the error of a refused file;
    - a count click, and both dropdowns, each asking the API for the right parameters;
    - a filter change going back to page 1, and paging both ways;
    - the changed fields and problems shown;
    - the empty, loading and error states;
    - only the answer to the latest filters shown, even when an older answer arrives last. Checked by removing the guard: the test then fails.
- **Checked by hand in a browser** (Playwright against the compose services, with the sample): the counts, the skip filter with its problems, and the reason filter's two conflict rows all show as expected, with no console errors.
- **Choices not spelled out in the plan**:
  - Dates aren't in the table, to keep it narrow; the API returns them.
  - Testing Library's `jest-dom` matchers and `user-event` aren't on the approved list, so the tests use plain assertions and `fireEvent`.
- **Status**: nothing ticked yet. The web UI and the UI tests are complete after Part 14.
- **Commits**: `e9f7a37` to `5ce8c33` on branch `part-13-upload-preview`, merged into the session branch.

### 2026-12-15 — Session 19: Part 14, apply, result and rejects download
- **AI** wrote all of Part 14 and its tests (6 new web tests, 27 in total; the PHP suite is unchanged at 301):
  - `web/src/ApplyPanel.tsx`, shown in the preview panel under the row count:
    - Before applying: "Nothing has been written to the database yet." and an Apply import button. The button reads "Applying…" and is disabled while the request runs.
    - After applying: a result panel, "Import applied", with the count of each action.
    - If the plan has changed since the preview (the API's 409, D20), the panel says nothing was applied and asks for a new preview. The button goes away, since applying the same preview again could only fail the same way. Any other error is shown, and the button stays for another try.
    - A "Download rejects.csv" link, with the number of rows not applied (every skip and conflict, D19), shown whenever there are any, before and after applying.
  - Tests (`web/src/ApplyPanel.test.tsx`, `fetch` mocked):
    - the apply request carries the preview's plan hash;
    - the button is disabled while the request runs;
    - the result panel shows each action's count;
    - the plan-changed message, and another error with a retry;
    - the download link's address and `download` attribute, its row count, and no link when every row is applied.
    - `App.test.tsx` also checks that the Apply button appears with a preview.
- **Checked by hand in a browser** (Playwright against the compose services, with the sample):
  - A preview made before someone else applied the same file is refused with the preview-again message.
  - A new preview shows 32 unchanged rows and applies.
  - rejects.csv downloads with its header and the 4 skip and conflict rows.
- **Choices not spelled out in the plan**:
  - There's no confirmation step before applying: the preview is the check, and the plan hash guards against anything changing after it.
  - The result shows the Applier's own counts, which match the preview's whenever the hash matches.
- **Status**: ticked the web UI deliverable (upload, preview with filters, apply, result, rejects.csv), and automated tests for PHP and the UI.
- **Commits**: `af41051` on branch `part-14-apply-result`, merged into the session branch.

### 2026-12-15 — Session 20: Part 15, README, DECISIONS and AI_USAGE
- **AI** drafted the three documents from this log and the code. They are first drafts, for the user to edit and check against the code:
  - `README.md`, in place of the starter's:
    - what an import does: the input, the actions and reasons, and the rules every import keeps;
    - setup, the web UI, the command line with its exit codes, and the HTTP API;
    - the tests, the configuration (environment variables, PHP settings, stored previews), and how it works.
  - `DECISIONS.md`: D1 to D27 (D5a and D5b apart), each as what the brief says, the ambiguity, the decision and why.
    - A section at the top names the two decisions that depart from the brief's wording, D1 and D23, and the two that follow it strictly where a looser reading was possible, D3 and D8.
    - Nothing on an MCP server, which was skipped.
  - `AI_USAGE.md`, expanded with the user's wording kept. New:
    - the cloud session, and the optional MCP server not being built;
    - a Building section and a Documentation note;
    - a second AI correction from the corrections log: the sample file's line endings.
- **Checked**: every command in the README was run as written, and its example outputs are copied from those runs. The checks: `composer install`, `create-schema`, the sample's dry run (JSON and text), the usage error, a preview through `curl`, PHPUnit (301 tests: 300 pass, 1 skips as root), the slow group (2 pass, 35 s), PHP_CodeSniffer, the web tests (27 pass) and the web build. The anchor links between the documents resolve.
- **Found, not fixed (outside this part; left for the user)**: run as `www-data`, the full PHP suite now has one failure, `BuiltInServerTest` (see the AI corrections log). Making the preview folder configurable, or giving the test its own, would fix it. The README's `www-data` command runs only `CsvReaderTest`, the file with the test it exists for (26 tests pass). **Fixed in Session 21** (`f4aa380`).
- **Brief wording**: the brief PDF wasn't available in this session. DECISIONS.md's "Brief" lines paraphrase this log and the starter files, without quotation marks, and need checking against the PDF. **Checked against the PDF in Session 21** (`ad9fbfd`).
- **Status**: ticked README.md, DECISIONS.md and AI_USAGE.md as first drafts, and the optional MCP server as skipped.
- **Commits**: `cb689a8` to `d7f4fd6` on branch `part-15-docs`, merged into the session branch.

### 2026-12-15 — Session 21: Review against the brief, and fixes
- **AI**: Fast-forwarded `main` to the cloud session's branch (`dc4baf4`), then reviewed the whole project against the brief PDF: what could fail grading, where the documents didn't match the PDF, and what an interviewer is likely to ask. **User** chose what to fix.
- **AI** fixed, one commit each:
  - `docker compose up` on a fresh clone: the api service's entrypoint runs `composer install` when `vendor/autoload.php` is missing, so `up`, and `docker compose run` before it, work straight away. Checked with `vendor/` moved aside: a dry run installed it and printed only the JSON (`035108f`).
  - Rows that stop before trailing columns that aren't required are valid; more fields than the header, or too few to reach a required column, are still `missing_field`. D16 revised (`41784a1`).
  - `PREVIEW_DIR` sets where the API stores previews, so `BuiltInServerTest` uses a temporary folder and the whole suite passes as `www-data` (`f4aa380`).
  - Import speed, measured locally with the 200,000-row file in `sync_test`:
    - Sample imported, then `ANALYZE`, then the large file: 509 s. `SET LOCAL plan_cache_mode = force_custom_plan` in the import's transaction: 30 s (`195e750`).
    - An `ANALYZE` while the large import is running: still many minutes, with the enrolment lookup's `(email, course_code) IN (...)` list as the running query. The lookup now joins the batch's pairs as a `VALUES` table: 32 s (`92d95bc`).
    - Without any `ANALYZE`: 34 s.
  - A dry run before `create-schema` compares the file with an empty database and writes nothing; an import without the tables still asks for `create-schema`. D22 updated (`61c94db`).
  - DECISIONS.md's "Brief" lines checked against the PDF and quoted where the wording matters. D4 and D19 are listed as departures from the brief's wording, and D19 notes that a newer repeated row in rejects.csv becomes an update if the file is imported again (`ad9fbfd`).
  - Comments that explained PHP itself, rather than this code, removed (`4f04012`).
  - The hidden instructions are described without their fixed values; the brief's is in tiny white text (`d62dc0c`).
- **Checked**: `docs/CONVENTIONS.md`: PSR-12 over `src`, `tests`, `bin/sync` and `public`; `strict_types` in every PHP file; PHP's globals read only in `public/index.php` and `Request::fromGlobals()`; TypeScript `strict` on, and no `any`. PHPUnit: 304 tests (303 pass, 1 skips as root), all 304 pass as `www-data`; the slow group passes (2 tests).
- **Status**: ticked "Code follows `docs/CONVENTIONS.md`".
- **Commits**: `035108f` onwards on branch `review-fixes`.

### 2026-12-16 — Session 22: Commit messages reworded
- **User**: Rewrote the messages of all 137 commits up to Session 21 (Parts 1–15, their merges and the review fixes) in a file outside the repository.
- **AI**: Checked each new message against its commit's diff and `docs/CONVENTIONS.md`, then applied them with `git filter-branch --msg-filter` over `main` and `review-fixes`. Unlike `git rebase`, it keeps the committer dates. Compared commit for commit with a backup branch, every tree, author, committer and date is unchanged; only the messages, and so the hashes, changed.
- **AI**: Replaced the 42 old hashes quoted in WORKLOG.md, DECISIONS.md and AI_USAGE.md (65 places) with the new ones (`8272295`). README.md quoted none. Earlier versions of these files, in the history, keep the old hashes.
- **Next**: merge `review-fixes` into `main`. GitHub's `main` still holds Parts 1–4 under their old hashes, so publishing needs a force push.
- **Commits**: `8272295` and this entry, on branch `review-fixes`.
