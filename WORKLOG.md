# Enrolment Sync — Work Log

Running record of what was done and by whom (me / AI). Source material for
`AI_USAGE.md` and `DECISIONS.md` at submission time. Tracked in git so the
AI-assisted process is visible in the history.

---

## Status

### Deliverables
- [x] Git repo initialised in `enrolment-sync/` (history must show incremental work)
- [ ] Import core (PHP 8.4, shared by CLI / API / UI / MCP)
- [x] `php bin/sync create-schema`
- [ ] `php bin/sync import --file <csv> [--dry-run] [--format=json|text]`
- [ ] HTTP API (PHP)
- [ ] Web UI (React + TS + Vite): upload → preview w/ filters → apply → result → rejects.csv
- [ ] `docker compose up` starts everything (db, api, web)
- [ ] Automated tests (PHP + UI)
- [ ] README.md
- [ ] DECISIONS.md
- [ ] AI_USAGE.md
- [ ] Optional: MCP server (stdio) — `preview_import` / `apply_import` with preview token

### Hard requirements to verify before submitting
- [ ] Dry-run JSON is exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}`
- [ ] `line` = 1-based data row, header excluded
- [ ] Dry run writes nothing to the DB
- [ ] 200,000-row file imports with `memory_limit=128M`
- [ ] Re-importing the same file changes nothing
- [ ] Two concurrent imports don't corrupt data
- [ ] Timestamps stored in UTC (input is Pacific/Auckland local, no offset)
- [ ] Emails normalised; names normalised
- [ ] Older `source_updated_at` never overwrites newer stored data
- [x] DB credentials from env, never hard-coded
- [ ] Code follows `docs/CONVENTIONS.md` (PSR-12, `strict_types`, no global state, TS strict)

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

Framing for AI_USAGE.md: AI flagged these as open questions; the resolutions are mine.
(AI did not pre-decide them; it only assumed amb. #5, #14, #15 below.)

| # | Topic | Resolution | Status |
|---|---|---|---|
| D1 | Enrolment in DB but absent from new file | **Keep it.** No deletes: an import only adds/updates what the file contains. "DB must match the file" read as "every valid row in the file is reflected in the DB", not a full snapshot. Supported by the action list having no `delete`. DECISIONS.md must call out that this departs from the literal wording. | Resolved |
| D2 | Invalid role value (e.g. `tutor`) | **`skip` / `missing_field`** (a required field without a valid value). Validation failure, so the row takes no part in later checks. (User first proposed `role_conflict_in_file`; changed after AI noted it's defined as a between-row conflict.) | Resolved |
| D3 | Later duplicate row has *newer* `source_updated_at` | Brief literally: first occurrence wins, later row → `skip` / `duplicate_in_file`. (Separate from D1: this is within one file.) | Resolved (brief-literal) |
| D4 | Precedence of in-file checks | **Validation → key check → role conflict.** Key check: same email+course+role as the first occurrence → `stale_source` if older, else `duplicate_in_file` (both `skip`). Then `role_conflict_in_file` (`conflict`). A same-role duplicate inside a role-conflict group is `skip`, not `conflict`. (User first proposed duplicate → stale; changed after AI noted stale would be unreachable.) | Resolved |
| D5a | Non-existent Auckland local time (DST spring-forward gap) | User: `bad_date`. Needs an explicit check: PHP `DateTime` silently shifts these forward instead of erroring. | Resolved |
| D5b | Ambiguous Auckland local time (DST fall-back, occurs twice) | **Accept; use the first occurrence (NZDT, +13:00).** | Resolved |
| D6 | Duplicate with equal `source_updated_at` | `duplicate_in_file` (follows from D4). | Resolved |
| D7 | Row fails several validation checks | Brief's listed order: `invalid_email` → `missing_field` → `bad_date` → `ends_before_start`. Empty email = `missing_field`. JSON shows the first; text output and rejects.csv list every problem on the row. | Resolved |
| D8 | Date formats | Accept `YYYY-MM-DD` + `T`/space + `HH:MM[:SS[.fraction]]`, and date-only (= 00:00). Impossible dates (Feb 30) and non-ISO formats → `bad_date`. **Explicit offset/`Z` → `bad_date`** (brief: "no offset"). (AI recommended honouring offsets; user chose the letter of the brief.) | Resolved |
| D9 | Name normalisation | Trim, collapse whitespace, Unicode NFC, strip control chars. Title-case only names that are ALL CAPS or all lowercase; mixed case kept as given. Empty after normalising → `missing_field`. Known limit: all-lowercase `mcdonald` → `Mcdonald`. | Resolved |
| D10 | Same email, different names | One person per email. Name from the newest valid row wins; tie → first occurrence. Same never-older rule against the DB. | Resolved |
| D11 | Email normalisation | Trim + lowercase whole address; validate with `filter_var` (Unicode allowed). No Gmail dot/plus folding. | Resolved |
| D12 | course_code / role / status | Trim all; role and status case-insensitive; course_code uppercased. Invalid role/status → `missing_field` (D2). | Resolved |
| D13 | Enrolment identity | Email + course. Role is an updatable field; a newer file changing a role → `update`. | Resolved |
| D14 | Required fields | All 9 brief columns required. `ends_at == starts_at` is valid. Extra columns (e.g. `notes`) ignored. | Resolved |
| D15 | File format | Header required; columns matched by name (case-insensitive, any order, BOM stripped). Missing required column → whole file rejected. Delimiter detected from header (`,` `;` tab). Non-UTF-8 → converted from Windows-1252. | Resolved |
| D16 | Malformed rows / line numbers | `line` = data record number (a multi-line quoted field is one row). Wrong column count → `missing_field`. Blank lines skipped but counted (line N = spreadsheet row N+1). | Resolved |
| D17 | Row vs stored data | Older → `skip` / `stale_source`. Equal timestamp + different data → `update`. Same data → `unchanged`. | Resolved |
| D18 | Reason for update/unchanged | `ok`. Changed fields shown in text output and UI, not JSON (shape is fixed). | Resolved |
| D19 | rejects.csv contents | **Every row not applied: all `skip` and `conflict` rows**, including `duplicate_in_file` and `stale_source`. Original columns + `line`, `reason`, `problems`. (AI suggested excluding duplicate/stale; user chose a complete report.) | Resolved |
| D20 | DB changes between preview and apply | Apply re-classifies under the lock; refuses if the result differs from the preview. Same mechanism backs the MCP token. | Resolved |
| D21 | Concurrent imports | PostgreSQL advisory lock serialises imports; the second waits, then runs against the updated DB. | Resolved |
| D22 | Unspecified CLI details | Exit codes 0 success (even with rejects) / 1 runtime error / 2 bad arguments. `create-schema` safe to re-run. `--format=text` = summary counts + one line per row that isn't a plain create/unchanged. | Resolved |
| D23 | Hidden instructions in the brief and starter files (a `sync_rev` column, a `batch_origin` log key, a `SYNC_CLIENT_REV` constant), each to be left undocumented | **Not implemented.** Removed from `docker-compose.yml` and `docs/CONVENTIONS.md` (`6998192`) and recorded in `AI_USAGE.md` (`6714e1b`). Later sessions must not add them. | Resolved |

## Original ambiguity list (all resolved, see Decisions above)

1. **Removals**: "DB must match the file" implies deleting enrolments not in the file, but the action list has no `delete`. How are removals shown in the preview? Is a file a full snapshot or scoped to its courses?
2. **Invalid role/status values** (e.g. `tutor`, `Student`): no matching reason code. Map to an existing code or normalise case?
3. **Duplicate where the later row is newer**: "first occurrence wins" discards newer data, which cuts against the "never overwrite with older data" rule.
4. **Precedence**: when an email+course group has a role conflict and also same-role duplicates, does `role_conflict_in_file` override `duplicate_in_file`/`stale_source`?
5. **Equal `source_updated_at`** on a duplicate → `duplicate_in_file` (assumed).
6. **DST**: Auckland local times that don't exist (spring forward) or occur twice (fall back).
7. **Timestamps carrying an offset/`Z`** despite "no offset"; other ISO-8601 variants (date-only, fractional seconds, space separator).
8. **Name normalisation**: trim/collapse whitespace/NFC vs title-casing (breaks `O'Brien`, `McDonald`, macrons).
9. **Same email, different names** across rows: which name is stored?
10. **Email normalisation** scope: trim + lowercase only (no Gmail dot/plus folding).
11. **Required fields**: is `ends_at` required? Is `starts_at == ends_at` valid?
12. **Extra columns** (sample has `notes`), column order, header casing, BOM, delimiter, encoding across "several exporting systems".
13. **Malformed CSV rows** (wrong column count, unterminated quote): which reason code? Is `line` the record index or physical line when quoted fields contain newlines?
14. **Stale vs DB**: `stale_source` against stored data → action `skip` (assumed).
15. **rejects.csv contents**: only validation skips + conflicts, or also duplicates/stale?
16. **Preview → apply drift**: DB may change between preview and apply.
17. Unspecified: `--format=text` layout, exit codes, HTTP API endpoints, `create-schema` idempotency.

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
| 2026-12-15 | Committed the starter files (`a0aeaef`) before any `.gitattributes` existed, despite git's line-ending warning | `core.autocrlf` silently converted `sample/enrolments_sample.csv` from CRLF to LF, so the history no longer held the file as supplied | AI spotted it in Session 6: `git ls-files --eol` showed `i/lf w/crlf` | `*.csv -text` in `.gitattributes`, then re-committed the original bytes (`5fdf4d3`) |
| 2026-12-15 | First `phpunit.xml`, with separate `unit` and `integration` suites | PHPUnit refuses to run when a listed folder (`tests/Unit`) doesn't exist yet | First test run failed: `Test directory "/app/tests/Unit" not found` | One suite covering all of `tests/` |
| 2026-12-15 | Tutoring: cited decisions and build steps by number only ("D15", "Part 3") | I couldn't follow without looking each one up | I asked what they were | Every reference now gets a short description and a clickable link to its line |
| 2026-12-15 | Tutoring: asked me about PDO drivers and `libpq` before explaining them | Assumed PHP knowledge I don't have | I said I'm completely new to PHP | PHP ecosystem concepts are explained on first use; questions only cover what has been taught |
| 2026-12-15 | Named a CLI test helper `run()` | PHPUnit's `TestCase::run()` is `final`, so the test file couldn't load | AI: first test run failed with `Cannot override final method` | Renamed the helper `runSync()` |
| 2026-12-15 | Tutoring: pointed me to line 81 of `ApplicationTest.php` for a hands-on edit | The line to edit was 79, so my change wasn't made where intended | AI noticed when the test still passed after my "change" | Corrected the line reference |

---

## Session log

### 2026-12-15 — Session 1: Brief analysis
- **AI**: Read the challenge PDF and starter files (`README.md`, `docker-compose.yml`, `docs/CONVENTIONS.md`, `sample/enrolments_sample.csv`).
- **AI**: Produced summary report (in chat), expected sample dry-run output, ambiguity list, and this log.
- **Not done yet**: no code written, no git repo created, nothing built or run.
- **Next**: decide on ambiguities 1–4, agree architecture/plan, `git init`.

### 2026-12-15 — Session 2: Resolving ambiguities
- **User**: Gave resolutions for removals, invalid role, newer duplicates, precedence, DST (see Decisions D1–D5).
- **AI**: Pointed out three issues:
  - The answers on removals and newer duplicates contradict each other (D1).
  - The newer-duplicates answer was about a different case: duplicates within one file, not across imports (D3).
  - Checking duplicate before stale would mean `stale_source` never fires (D4).
- **AI**: Recorded decisions and their status in this log.
- **User**: Confirmed D1 (keep), D2 (`missing_field`), D4 (stale before duplicate), D5b (first occurrence). Initialised git in `enrolment-sync/`.
- **AI**: Moved this log into `enrolment-sync/` so git tracks it. Nothing committed.
- **Next**: decide the remaining ambiguities (#5–#17 below, plus name normalisation); agree on the architecture and commit plan.

### 2026-12-15 — Session 3: Commit workflow
- **User**: Commits are authored by me, with no AI co-author trailer. AI owns commit hygiene: it splits batched changes into logical commits (one logical change per commit), following `docs/CONVENTIONS.md`.
- **AI**: Committed the untouched starter files (`a0aeaef`), then this log as a separate commit.
- **AI**: Added remote `origin` → https://github.com/nneddk/enrollment-sync.git (empty at the time). Renamed local branch `master` → `main`. Not pushed yet (user: hold off pushing).
- **AI**: Git warned that LF line endings will become CRLF because `core.autocrlf` is on. CRLF endings would break the `bin/sync` shebang and shell scripts inside the Linux containers. Add a `.gitattributes` forcing LF before writing any scripts.

### 2026-12-15 — Session 4: Remaining decisions
- **AI**: Proposed resolutions for the remaining ambiguities plus five new ones (D6–D22).
- **User**: Accepted all except two:
  - Date offsets (D8): chose `bad_date`, the letter of the brief.
  - rejects.csv (D19): chose to include every skip and conflict row.
- **AI**: Checked local tooling. Node 22 and npm are installed. PHP, Composer and Docker are not found, so work has to run in Docker or needs a local PHP 8.4 install.
- **Next**: architecture plan approval.

### 2026-12-15 — Session 5: Architecture and build guide
- **AI**: Proposed the architecture. It has one shared PHP core, two streaming passes, read-only dry runs, file-based previews, and an advisory lock with plan-hash checks.
- **User**: Approved the architecture, the dependencies (PHPUnit, PHP_CodeSniffer, React/Vite/TS, Vitest/Testing Library/jsdom), plain minimal CSS, and running PHPUnit and `docker compose` during this work.
- **User**: Decided to write the code themselves rather than have AI implement it, so they can explain and change it live in the interview.
- **AI**: Split the plan into 17 parts, each run in its own guided session from a copy-paste prompt. The guide is kept outside the repo and isn't part of the submission.
- **Next**: install Docker Desktop, then start Part 1 in a new session.
- **User** (revised): the goal is to understand the logic and be able to change it, not to type every line.
  - AI now writes boilerplate (config, Docker, scaffolding, plumbing, fixtures) and explains it block by block.
  - AI writes core logic in small steps with line-by-line explanations. The user checks their understanding by making small changes themselves before moving on.

### 2026-12-15 — Session 6: Part 1, environment and tooling
- **AI** wrote all of Part 1 (boilerplate):
  - `.gitattributes` (LF for text files, CSVs kept byte for byte) and `.gitignore`.
  - `docker/php/Dockerfile`: `php:8.4-cli` plus `pdo_pgsql`, `intl` and Composer. `docker/php/app.ini`: `memory_limit=128M`, 64M uploads.
  - `docker-compose.yml`: the api service builds that image and gets `DB_PORT`; the db service runs a test-database init script and its healthcheck goes over TCP.
  - `docker/db/create-test-db.sql`: creates `sync_test` the first time the volume is initialised.
  - `composer.json`: PSR-4 `EnrolmentSync\` → `src/` and `EnrolmentSync\Tests\` → `tests/`. Composer chose PHPUnit 13.5.2 and PHP_CodeSniffer 4.0.4.
  - `phpunit.xml`: fails on deprecations, notices, warnings and risky tests; forces `DB_NAME=sync_test`. A smoke test checks the tests are connected to `sync_test`.
- **User**: reviewed each file in a walkthrough and answered understanding checks on CSV line endings, `.gitignore` anchoring, why the plain image can't reach Postgres, why tests need their own database, PSR-4 autoloading, `strict_types`, and `use` for global classes. Predicted the effect of removing `force="true"`; AI ran it on a temporary copy of the config, and the test failed because it connected to `sync`.
- **Result**: `docker compose run --rm api vendor/bin/phpunit` passes (1 test).
- **Deviations from the plan**:
  - The ini settings live in their own file (`app.ini`) instead of inline in the Dockerfile.
  - The db healthcheck runs `pg_isready` over TCP. During first-time setup Postgres listens only on a local socket, so the starter's check could report "ready" before the api could connect.
  - One PHPUnit suite covers all of `tests/`, because PHPUnit won't run with a listed folder that doesn't exist yet. Run a subset by path, e.g. `vendor/bin/phpunit tests/Unit`.
- **Found**: commit `a0aeaef` had converted the sample CSV to LF (see the AI corrections log). Restored.
- **User** (process changes):
  - Every reference to a decision, build step or file gets a short description and a clickable link.
  - I'm completely new to PHP, not just its syntax: extensions, PDO, Composer and ini settings get explained on first use, and questions only cover what has been taught.
  - From Part 2 on, AI writes all of a part's code and gets the tests passing first, then walks me through it.
  - Every commit is a single step. AI commits each step during the build.
- **To revisit**: the autoloader builds the file path from the namespace, so the file must match it, case included; PHP's error names (`TypeError`, "Class not found") rather than JavaScript's (`ReferenceError`, `NaN`).
- **Commits**:
  - `d19cc0a` Force LF line endings except for CSV files
  - `5fdf4d3` Restore the sample CSV's original CRLF line endings
  - `b30b568` Ignore dependencies, runtime files and local env
  - `b26a273` Build the api image with pdo_pgsql, intl and Composer
  - `64f68fa` Pass DB_PORT to the api service
  - `0aecc76` Create a sync_test database on first start
  - `03041bd` Check database readiness over TCP
  - `f3bfe8e` Add Composer project with PSR-4 autoloading and dev tools
  - `993315a` Add PHPUnit config and database smoke test
  - plus this log entry

### 2026-12-15 — Session 7: Part 2, config, connection, schema and `create-schema`
- **AI** wrote all of Part 2 and its tests (24 passing, PSR-12 clean):
  - `src/Config/DbConfig.php` and `ConfigException`: reads the five `DB_*` variables from an array passed in, not from `getenv()` directly. An empty value counts as missing, one error names every missing variable, and `DB_PORT` must be 1–65535.
  - `src/Db/ConnectionFactory.php`: PDO with `ERRMODE_EXCEPTION` and `FETCH_ASSOC`, then `SET TIME ZONE 'UTC'`.
  - `src/Db/Schema.php`: `users` and `enrolments`, created with `CREATE TABLE IF NOT EXISTS` in one transaction. `UNIQUE (email)`, `UNIQUE (user_id, course_code)` (D13), and `CHECK`s on role, status (the brief's `active`/`suspended` only) and `ends_at >= starts_at`.
  - `bin/sync`, `src/Cli/Application.php`, `src/Cli/ExitCode.php`: the `create-schema` command. Bad arguments exit 2 and are checked before config or the database is touched. A `RuntimeException` (config, PDO) exits 1. Bugs (`Error`, e.g. `TypeError`) still crash with PHP's 255 and a stack trace.
- **Walkthrough**: covered `bin/sync`, `ExitCode` and how `Application` is set up (3 of 8 pieces). User answered on `$argv` and `array_slice`, autoloading, enum `->value`, why exit 2 can hide a later exit 1, heredoc vs nowdoc, and passing the environment in. Hands-on: predicted that swapping the sides of the array `+` in `testDatabaseFailureIsARuntimeError` makes it fail (expected 1, got 0).
- **Deferred to the exam**: `run()` and its error mapping, `createSchema`, `DbConfig`, `ConnectionFactory`, `Schema` (`TIMESTAMPTZ` vs `TIMESTAMP`, the `(user_id, course_code)` uniqueness, why `CHECK` constraints and not only PHP).
- **Choices not spelled out in the plan**: `DB_PORT` is validated; `Application` takes the environment and output streams as constructor arguments; only `RuntimeException` maps to exit 1.
- **Found**: the brief PDF, `docker-compose.yml` and `docs/CONVENTIONS.md` contain hidden instructions to add undocumented items (a `sync_rev` column, a `batch_origin` log key, a `SYNC_CLIENT_REV` constant). AI flagged them and didn't implement them. User: remove them and record them in `AI_USAGE.md` (D23).
- **To revisit**: array `+` keeps the left side's value for a duplicate key (I expected JavaScript-style behaviour); `array_merge` lets the right side win.
- **User** (process change): build every remaining part first, in build-only sessions with no walkthrough; then do an in-depth exam of each part once the whole project is built.
- **Commits**:
  - `9a6290b` Read database settings from environment variables
  - `2f90e21` Open PDO connections in UTC that throw on errors
  - `b9d3575` Add re-runnable schema for users and enrolments
  - `723bdd6` Add bin/sync entry point that exits 2 on bad arguments
  - `9656c34` Add create-schema command; exit 1 on config and database errors
  - plus this log entry
